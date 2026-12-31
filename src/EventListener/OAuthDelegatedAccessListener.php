<?php

declare(strict_types=1);

namespace ControleOnline\EventListener;

use ControleOnline\Security\OAuthAccessTokenAuthenticator;
use ControleOnline\Service\ApiCatalog\ApiCatalog;
use ControleOnline\Service\OAuthOperableCompanies;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Limits a token issued for an external service, e.g. the MCP (api-community#1144), to what the catalog offers
 * its user: consented scopes, no undeclared mutation, only the user's own companies. Without this, a token
 * consented as mcp:read would be as good as a login.
 *
 * Runs after routing (32) and authentication (8); the endpoint's own security still applies.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 4)]
final class OAuthDelegatedAccessListener
{
    private const CATALOG_PATH = '/api-catalog';
    /** Fields that name a company (the MCP rule of api-platform-mcp#284). */
    private const COMPANY_FIELDS = ['company_id', 'provider_id', 'destination_company_id'];
    /** Also checked when the user ticked companies on consent. */
    private const COMPANY_FILTERS = ['company', 'provider'];

    public function __construct(private readonly ApiCatalog $catalog, private readonly OAuthOperableCompanies $companies)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->attributes->has(OAuthAccessTokenAuthenticator::DELEGATED_CLAIMS_ATTRIBUTE)) {
            return;
        }

        $scopes = preg_split('/\s+/', (string) $request->attributes->get('oauth_scopes')) ?: [];
        if (!in_array('mcp:read', $scopes, true)) {
            $this->deny($event, 'insufficient_scope');
        } elseif ($request->getPathInfo() !== self::CATALOG_PATH
            && !$this->catalog->allows($request, in_array('mcp:write', $scopes, true))) {
            $this->deny($event, 'operation_not_available');
        } elseif (!$this->staysInOperableCompanies($request)) {
            $this->deny($event, 'company_not_authorized');
        }
    }

    private function deny(RequestEvent $event, string $error): void
    {
        $event->setResponse(new JsonResponse(['error' => $error], JsonResponse::HTTP_FORBIDDEN));
    }

    /** The endpoint still checks access by itself; this keeps chain companies out, as list_my_companies does. */
    private function staysInOperableCompanies(Request $request): bool
    {
        $fields = $request->attributes->has(OAuthAccessTokenAuthenticator::COMPANY_IDS_ATTRIBUTE)
            ? [...self::COMPANY_FIELDS, ...self::COMPANY_FILTERS]
            : self::COMPANY_FIELDS;
        $named = $this->namedCompanies($request, $fields);

        return $named === [] || array_diff($named, array_column($this->companies->list($request), 'id')) === [];
    }

    /**
     * @param list<string> $fields
     * @return list<int> 0 stands for a value that is not a company id
     */
    private function namedCompanies(Request $request, array $fields): array
    {
        $body = json_decode($request->getContent(), true);
        $named = [];
        foreach ([$request->query->all(), $request->request->all(), $request->attributes->all(), is_array($body) ? $body : []] as $values) {
            foreach (array_intersect_key($values, array_flip($fields)) as $value) {
                foreach (is_array($value) ? $value : [$value] as $id) {
                    if ($id === null || $id === '') {
                        continue;
                    }
                    // 12, "12" or the IRI "/people/12".
                    $named[] = preg_match('#^(?:/people/)?(\d+)$#D', is_scalar($id) ? (string) $id : '', $matches) === 1 ? (int) $matches[1] : 0;
                }
            }
        }

        return $named;
    }
}
