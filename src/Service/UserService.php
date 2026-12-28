<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Email;
use ControleOnline\Entity\Language;
use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Entity\Timezone;
use ControleOnline\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Exception;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;

class UserService
{
    use UserManagementAuthorizationTrait;
    use AccountRegistrationTrait;
    use UserTimezoneResolverTrait;

    private $request;

    public function __construct(
        private EntityManagerInterface $manager,
        private UserPasswordHasherInterface $passwordHasher,
        private FileService $fileService,
        private Security $security,
        private PeopleRoleService $peopleRoleService,
        private RequestStack $requestStack,
        private ?PasswordPolicyService $passwordPolicy = null,
        private ?CentralUserRegistrar $centralRegistrar = null,
    ) {
        $this->request = $requestStack->getCurrentRequest();
    }

    public function changePassword(User $user, $password)
    {
        $this->denyUnlessCanManagePeople($user->getPeople());

        if ($this->passwordPolicy instanceof PasswordPolicyService) {
            $this->passwordPolicy->assertValid(is_string($password) ? $password : null);
        }

        $hashedPassword = $this->passwordHasher->hashPassword($user, $password);
        $user
            ->setHash($hashedPassword)
            ->clearPasswordChangeRequirement();

        $this->manager->persist($user);
        $this->manager->flush();
        return $user;
    }

    public function changePasswordFromContent(User $user, ?string $content)
    {
        $payload = $this->decodePayload($content);
        if (!isset($payload['password'])) {
            throw new BadRequestHttpException('password is required');
        }

        return $this->changePassword($user, $payload['password']);
    }

    /**
     * Apply a temporary password for recovery flow (PUBLIC, no securityFilter).
     */
    public function applyTemporaryPassword(
        User $user,
        string $plainPassword,
        \DateTimeImmutable $deadline
    ): User {
        $hashedPassword = $this->passwordHasher->hashPassword($user, $plainPassword);
        $user
            ->setHash($hashedPassword)
            ->setMustChangePassword(true)
            ->setPasswordChangeDeadline($deadline);

        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    /**
     * Change password in recovery-link context (tokens already validated).
     */
    public function changePasswordForRecovery(User $user, string $password): User
    {
        if ($this->passwordPolicy instanceof PasswordPolicyService) {
            $this->passwordPolicy->assertValid(is_string($password) ? $password : null);
        }

        $hashedPassword = $this->passwordHasher->hashPassword($user, $password);
        $user
            ->setHash($hashedPassword)
            ->clearPasswordChangeRequirement()
            ->setOauthHash(null)
            ->setLostPassword(null);

        $this->manager->persist($user);
        $this->manager->flush();
        return $user;
    }

    public function changeApiKey(User $user)
    {
        $this->denyUnlessCanManagePeople($user->getPeople());

        $user->generateApiKey();

        $this->manager->persist($user);
        $this->manager->flush();
        return $user;
    }

    public function discoveryUser($email, $password, $firstName, $lastName)
    {
        $user = $this->manager->getRepository(User::class)
            ->findOneBy([
                'username' => $email,
            ]);

        $people = $this->discoveryPeople($email, $firstName, $lastName);

        if (!$user) {
            $user = $this->createUser($people, $email, $password);
        }

        return $user;
    }

    public function getUserSession(User $user)
    {
        $resolvedRoles = $user->getPeople()->getId()
            ? $this->peopleRoleService->getGrantedRoles($user->getPeople())
            : [];
        $user->setResolvedRoles($resolvedRoles);

        $timezone = $user->getTimezone();
        $email = '';
        $code = '';
        $number = '';

        if ($user->getPeople()->getEmail()->count() > 0) {
            $email = $user->getPeople()->getEmail()->first()->getEmail();
        }

        if ($user->getPeople()->getPhone()->count() > 0) {
            $phone = $user->getPeople()->getPhone()->first();
            $code = $phone->getDdd();
            $number = $phone->getPhone();
        }

        return [
            'id' => $user->getPeople()->getId(),
            'username' => $user->getUsername(),
            'name' => $user->getPeople()->getName(),
            'alias' => $user->getPeople()->getAlias(),
            'nickname' => $user->getPeople()->getAlias(),
            'roles' => $resolvedRoles,
            'api_key' => $user->getApiKey(),
            'people' => $user->getPeople()->getId(),
            'language' => $user->getPeople()->getLanguage()?->getLanguage(),
            'mycompany' => $this->getCompanyId($user),
            'realname' => $this->getUserRealName($user->getPeople()),
            'avatar' => $user->getPeople()->getId()
                ? $this->fileService->getFileUrl($user->getPeople())
                : '',
            'email' => $email,
            'phone' => sprintf('%s%s', $code, $number),
            'active' => (int) $user->getPeople()->getEnabled(),
            'must_change_password' => $user->isMustChangePassword(),
            'password_change_deadline' => $user->getPasswordChangeDeadline()
                ? $user->getPasswordChangeDeadline()->format(\DateTimeInterface::ATOM)
                : null,
            'password_change_expired' => $user->hasExpiredPasswordChangeDeadline(),
            'timezone_id' => $timezone?->getId(),
            'timezone' => $timezone ? [
                'id' => $timezone->getId(),
                'name' => $timezone->getName(),
            ] : null,
        ];
    }

    private function getUserRealName(People $people): string
    {
        $realName = 'John Doe';

        if ($people->getPeopleType() == 'J') {
            $realName = $people->getAlias();
        } else {
            if ($people->getPeopleType() == 'F') {
                $realName = $people->getName() . ' ' . $people->getAlias();
                $realName = trim($realName);
            }
        }

        return $realName;
    }

    public function discoveryPeople($mail, $firstName = '', $lastName = '')
    {
        $people = null;

        $email = $this->manager->getRepository(Email::class)
            ->findOneBy([
                'email' => $mail,
            ]);
        if ($email) {
            $people = $email->getPeople();
        } else {
            $email = new Email();
            $email->setEmail($mail);
            $this->manager->persist($email);
        }

        if (!$people) {
            $lang = $this->manager->getRepository(Language::class)->findOneBy(['language' => 'pt-BR']);
            $people = new People();
            $people->setAlias($firstName);
            $people->setName($lastName);
            $people->setLanguage($lang);
            $email->setPeople($people);
            $this->manager->persist($email);
        }

        $this->manager->persist($people);
        $this->manager->flush();
        return $people;
    }

    public function createUser(People $people, $username, $password, ?Timezone $timezone = null)
    {
        $this->denyUnlessCanManagePeople($people);

        if ($this->passwordPolicy instanceof PasswordPolicyService) {
            $this->passwordPolicy->assertValid(is_string($password) ? $password : null);
        }

        $user = $this->manager->getRepository(User::class)
            ->findOneBy([
                'username' => $username,
            ]);

        if ($user) {
            throw new Exception("User already exists", 301);
        }

        $user = $this->buildNewUser($people, $username, $password, $timezone ?? $this->resolveDefaultTimezone());
        $this->persistAndRegisterCentrally([$user], $user, is_string($password) ? $password : null);
        return $user;
    }

    /**
     * Persists the new user and, with the central login ON (SSO_CENTRAL_ENABLED), creates/links it in the auth
     * inside the same transaction: if the auth refuses, the creation is rolled back (fail-closed). With the flag
     * OFF this is exactly persist + flush, as before.
     *
     * @param list<object> $entities
     */
    private function persistAndRegisterCentrally(array $entities, User $user, ?string $plainPassword): void
    {
        $central = $this->centralRegistrar?->isEnabled() ? $this->centralRegistrar : null;
        $connection = $central ? $this->manager->getConnection() : null;
        $connection?->beginTransaction();
        try {
            foreach ($entities as $entity) {
                $this->manager->persist($entity);
            }
            $this->manager->flush();
            $central?->register($user, $plainPassword);
            $connection?->commit();
        } catch (\Throwable $e) {
            if ($connection !== null && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }

    private function buildNewUser(People $people, string $username, string $password, Timezone $timezone): User
    {
        $user = new User();
        $user->setPeople($people);
        $user->setHash($this->passwordHasher->hashPassword($user, $password));
        $user->setUsername($username);
        $user->setTimezone($timezone);
        return $user;
    }

    public function createUserFromContent(?string $content)
    {
        $payload = $this->decodePayload($content);

        if (
            !isset($payload['people']) ||
            !isset($payload['username']) ||
            !isset($payload['password'])
        ) {
            throw new BadRequestHttpException('people, username and password are required');
        }

        $people = $this->resolvePeopleFromPayload($payload['people']);
        if (!$people instanceof People) {
            throw new BadRequestHttpException('people not found');
        }

        return $this->createUser(
            $people,
            $payload['username'],
            $payload['password'],
            $this->resolveTimezoneForUserCreate($payload)
        );
    }

    public function deleteUser(People $person, int $userId): bool
    {
        $this->denyUnlessCanManagePeople($person);

        try {
            $this->manager->getConnection()->beginTransaction();

            if ($userId <= 0) {
                throw new \InvalidArgumentException('Document id is not defined');
            }

            $users = $this->manager->getRepository(User::class)->findBy(['people' => $person]);
            if (count($users) === 1) {
                throw new \InvalidArgumentException('Deve existir pelo menos um usuário');
            }

            $user = $this->manager->getRepository(User::class)->findOneBy([
                'id' => $userId,
                'people' => $person,
            ]);

            if (!$user instanceof User) {
                throw new \InvalidArgumentException('Person user was not found');
            }

            $this->manager->remove($user);
            $this->manager->flush();
            $this->manager->getConnection()->commit();

            return true;
        } catch (\Exception $e) {
            if ($this->manager->getConnection()->isTransactionActive()) {
                $this->manager->getConnection()->rollBack();
            }

            throw new \InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }

    public function deleteUserFromContent(People $person, ?string $content): bool
    {
        $payload = $this->decodePayload($content);

        return $this->deleteUser(
            $person,
            (int) ($payload['id'] ?? 0)
        );
    }

    public function getCompany(User $user)
    {
        $peopleLink = $user->getPeople()->getLink()->first();

        if ($peopleLink !== false && $peopleLink->getCompany() instanceof People) {
            return $peopleLink->getCompany();
        }
    }

    public function getCompanyId(User $user)
    {
        $company = $this->getCompany($user);
        return $company ? $company->getId() : null;
    }

    public function securityFilter(QueryBuilder $queryBuilder, $resourceClass = null, $applyTo = null, $rootAlias = null): void
    {
        $tokenUser = $this->security->getToken()?->getUser();
        if (is_object($tokenUser) && method_exists($tokenUser, 'getRoles') && in_array('ROLE_SUPER', $tokenUser->getRoles() ?: [], true)) {
            return;
        }

        $myPeople = $this->getMyPeople();
        $managedCompanyIds = array_map(
            static fn(People $company): int => (int) $company->getId(),
            array_filter(
                $this->getManagedCompanies(),
                fn(People $company): bool => $this->isPeopleEnabled($company)
            )
        );

        if (!$myPeople instanceof People && $managedCompanyIds === []) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }

        $peopleAlias = 'user_people';
        if (!in_array($peopleAlias, $queryBuilder->getAllAliases(), true)) {
            $queryBuilder->innerJoin(sprintf('%s.people', $rootAlias), $peopleAlias);
        }

        $peopleLinkAlias = 'user_people_link';
        if (!in_array($peopleLinkAlias, $queryBuilder->getAllAliases(), true)) {
            $queryBuilder->leftJoin(
                PeopleLink::class,
                $peopleLinkAlias,
                'WITH',
                sprintf(
                    '%s.people = %s.id AND %s.enable = true',
                    $peopleLinkAlias,
                    $peopleAlias,
                    $peopleLinkAlias
                )
            );
        }

        $companyAlias = 'user_people_company';
        if (!in_array($companyAlias, $queryBuilder->getAllAliases(), true)) {
            $queryBuilder->leftJoin(
                sprintf('%s.company', $peopleLinkAlias),
                $companyAlias,
                'WITH',
                sprintf('%s.enable = true', $companyAlias)
            );
        }

        $visibilityConditions = [];
        if ($myPeople instanceof People) {
            $visibilityConditions[] = sprintf('%s.id = :myPeopleId', $peopleAlias);
            $queryBuilder->setParameter('myPeopleId', (int) $myPeople->getId());
        }

        if ($managedCompanyIds !== []) {
            $visibilityConditions[] = sprintf('%s.id IN(:managedCompanies)', $companyAlias);
            $queryBuilder->setParameter('managedCompanies', $managedCompanyIds);
        }

        if ($visibilityConditions === []) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }

        $queryBuilder->andWhere($queryBuilder->expr()->orX(...$visibilityConditions));
    }

    public function getMyPeople(): ?People
    {
        $token = $this->security->getToken();
        if (!$token) {
            return null;
        }

        $currentUser = $token->getUser();
        if (!is_object($currentUser) || !method_exists($currentUser, 'getPeople')) {
            return null;
        }

        return $currentUser->getPeople();
    }

    public function getMyCompanies(): array
    {
        return $this->peopleRoleService->getAccessibleCompaniesForPeople(
            $this->getMyPeople(),
            PeopleLink::EMPLOYEE_LINK
        );
    }

    public function getManagedCompanies(): array
    {
        return $this->peopleRoleService->getAccessibleCompaniesForPeople(
            $this->getMyPeople(),
            PeopleLink::MANAGER_LINK
        );
    }

    /**
     * Resolve People from payload value: numeric id, "/people/{id}" IRI, or plain digit string.
     */
    private function resolvePeopleFromPayload(mixed $rawPeople): ?People
    {
        if ($rawPeople === null || $rawPeople === '') {
            return null;
        }

        $peopleId = null;
        if (is_int($rawPeople) || (is_string($rawPeople) && preg_match('#^\d+$#', trim($rawPeople)))) {
            $peopleId = (int) $rawPeople;
        } elseif (is_string($rawPeople) && preg_match('#^/people/(\d+)$#', trim($rawPeople), $m)) {
            $peopleId = (int) $m[1];
        } elseif (is_array($rawPeople)) {
            $candidate = $rawPeople['id'] ?? $rawPeople['@id'] ?? null;
            if ($candidate !== null) {
                return $this->resolvePeopleFromPayload($candidate);
            }
        }

        if ($peopleId === null || $peopleId <= 0) {
            return null;
        }

        $people = $this->manager->getRepository(People::class)->find($peopleId);
        return $people instanceof People ? $people : null;
    }


    private function decodePayload(?string $content): array
    {
        if (!is_string($content) || trim($content) === '') {
            return [];
        }

        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }
}
