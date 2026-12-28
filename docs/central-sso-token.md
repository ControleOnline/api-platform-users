# Token central SSO nesta API (app-community#2331)

`CentralTokenAuthenticator` aceita `Authorization: Bearer <jwt>` emitido por auth.controleonline.com, **ao lado** do `API-KEY` legado (que continua valendo até a prova real, app-community#2332).

- Desligado por padrão. Liga por ambiente com `SSO_CENTRAL_ENABLED=1` + `SSO_TOKEN_SECRET` (≥ 32 bytes, o mesmo do api-auth; fica no TeamPass, não no repositório).
- Valida assinatura (HS256), emissor, expiração e exige `tenant` do token = tenant da requisição. Token do tenant A é negado no B; ticket de seleção (sem `uid`) é negado.
- O `uid` precisa ser um usuário habilitado do banco do tenant da requisição.
- Contrato do token: api-auth `docs/technical/sso-model-and-token.md`.
- Ligar na API: acrescentar `ControleOnline\Security\CentralTokenAuthenticator` na frente de `custom_authenticators` do firewall `main` em api-community (depois da release deste pacote).
