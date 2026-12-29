# Token central SSO nesta API (app-community#2331)

`CentralTokenAuthenticator` aceita o JWT emitido por auth.controleonline.com em `Authorization: Bearer <jwt>` **ou** no cabeçalho `API-TOKEN`/`API-KEY` que os apps já mandam (ambiente protegido usa `Authorization` para HTTP Basic). Funciona **ao lado** do `API-KEY` legado, que continua valendo até a prova real (app-community#2332). O `TokenAuthenticator` legado ignora valor com formato de JWT.

- Desligado por padrão. Liga por ambiente com `SSO_CENTRAL_ENABLED=1` + `SSO_TOKEN_SECRET` (≥ 32 bytes, o mesmo do api-auth; fica no TeamPass, não no repositório).
- Valida assinatura (HS256), emissor, expiração e exige `tenant` do token = tenant da requisição. Token do tenant A é negado no B; ticket de seleção (sem `uid`) é negado.
- O `uid` precisa ser um usuário habilitado do banco do tenant da requisição e, quando o token traz `people`, a pessoa desse usuário.
- Outro host de app do mesmo banco vale como o mesmo tenant: os `aliases` de `SSO_TENANT_KEYS` (o mesmo JSON da sincronização SSO, api-community#1064; aqui só o agrupamento de hosts é lido, as chaves não).
- `GET /sso/session` (só com token central): devolve o mesmo payload do `POST /token` para o usuário resolvido neste tenant, **sem** `api_key`, mais `sso: {tenant, company, expires_at}`. É a ponte do app depois do handoff do SSO.
- Contrato do token: api-auth `docs/technical/sso-model-and-token.md`.
- Ligar na API: acrescentar `ControleOnline\Security\CentralTokenAuthenticator` na frente de `custom_authenticators` do firewall `main` em api-community (depois da release deste pacote).
