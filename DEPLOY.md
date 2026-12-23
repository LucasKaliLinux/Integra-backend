# DEPLOY — Runbook de produção/homologação (backend)

Checklist do que rodar ao subir o backend. Nem tudo roda sempre — está separado por
**quando**. Fonte: `database/seeders/DatabaseSeeder.php`, `app/Console/Commands/*`,
`routes/console.php`. Mantenha este arquivo atualizado quando criar seed/comando novo.

> Ambiente: Laravel 12, MySQL `integra`. Hospedagem compartilhada (Hostinger) — ver a
> seção **Cron / fila** sobre a limitação de `proc_open`.

---

## 1. Todo deploy (atualização de código)

```sh
# dentro de backend/
git pull origin redesign
composer install --no-dev --optimize-autoloader   # só se mudou dependência
php artisan migrate                                # ⚠ roda TUDO que estiver pendente
php artisan config:clear && php artisan route:clear # (ou cache:* se usar cache de config)
```

⚠️ **`migrate` em produção roda todas as migrations pendentes**, não só a última feature.
Rode `php artisan migrate:status` ANTES se o ambiente estiver atrás — produção já ficou
defasada (lote antigo) e tem migrations de backfill (ex.: `backfill_gabinetes_cortesia`,
que **preserva contas existentes** — não pule). Suba em ordem; não force.

**Frontend** (repos separados `Frontend/` e `Frontend admin/`):
```sh
git pull origin redesign
npm ci
npm run build        # NÃO use build:dev em produção
```

---

## 2. Ambiente NOVO (primeira subida / banco zerado)

Dados de referência que o `DatabaseSeeder` já encadeia:
```sh
php artisan db:seed      # EsferaGoverno, TipoOrgao, OrgaoGoverno,
                         # CategoriaInvestimento, TipoAcao, StatusAcao
```

Seeders que **NÃO estão** no `DatabaseSeeder` e precisam ser rodados à mão conforme o
ambiente (confirme a necessidade de cada um — esta é a pegadinha de "seeders manuais por
ambiente"):
```sh
php artisan db:seed --class=RoleSeeder                 # papéis/permissões (spatie) — CRÍTICO
php artisan db:seed --class=ClassificacaoSeeder        # classificações de liderança
php artisan db:seed --class=RadarFonteSeeder           # fontes RSS do Radar
php artisan db:seed --class=MunicipioEmancipacaoSeeder # datas de aniversário de municípios
```

One-offs de carga de dados (rodar só quando for popular, geralmente uma vez):
```sh
php artisan db:seed --class=LiderancasConsolidadoSeeder # planilha consolidada de lideranças
php artisan db:seed --class=MigrateOldAcoesSeeder       # migração de ações antigas
php artisan db:seed --class=addNewOrgaoSeeder           # acréscimo incremental de órgãos
```

`php artisan storage:link` **não é necessário** para fotos de liderança/candidato/ação
(disco privado, servidas por endpoint autenticado). Só crie o link se algo for servido
de `public/storage`.

---

## 3. Importações / reindex (one-off, quando a feature pede)

```sh
# Base eleitoral do TSE (lideranças políticas): dados + fotos (ver tse:importar --help)
php artisan tse:importar votacao      --ano=2024   # tipo: votacao|candidaturas|eleitores
php artisan tse:importar-fotos storage/app/foto_cand_2024_BA.zip --ano=2024  # idempotente; pode apagar o zip depois

# Busca universal: reconstrói a coluna desnormalizada `busca`
php artisan busca:reindex                 # todas as entidades
php artisan busca:reindex --entidade=acoes # ex.: após importar/mexer em fotos (legendas)
# OBRIGATÓRIO após a migration de participantes de foto (Trabalho): sem isto,
# fotos ANTIGAS não serão encontradas pelo NOME dos participantes recém-cadastrados.
# (as novas já entram no índice na hora pelo controller).

# Radar: recasar notícias / backfill (manutenção)
php artisan noticias:recasar
php artisan radar:backfill-nome-urna
```

---

## 4. Cron / fila (configurar uma vez por ambiente)

**Scheduler** — por causa do `proc_open` desabilitado no Hostinger, o agendamento usa
`Schedule::call()` (ver `routes/console.php`). Basta UMA entrada de cron chamando o
`schedule:run` a cada minuto:
```sh
* * * * * cd /caminho/para/backend && php artisan schedule:run >> /dev/null 2>&1
```
Tarefas agendadas (não precisa chamar à mão; o `schedule:run` dispara):
- `atividades:fechar-sessoes-inativas` — a cada 10 min
- `trials:expirar` — 03:00
- `onboarding:limpar-pre-cadastros` — 03:30
- `radar:coletar` — de hora em hora
- `feed:expurgar` — 04:00 (retém 90 dias)
- `liderancas:atualizar-pontuacao` — 04:15 (ranking/engajamento)
- `noticias:limpar` — 04:30 (retém 30 dias)

**Fila** — `QUEUE_CONNECTION=database`. Precisa de um worker vivo para imports, export de
PDF, webhooks do Asaas e notificações enfileiradas:
```sh
php artisan queue:work --tries=3 --stop-when-empty   # ou supervisord/queue:listen conforme o host
```

---

## 5. Gotchas de ambiente (quase nunca é bug de código)

- **"Invalid signature" em links assinados / webhook** → `APP_KEY` divergente entre app e
  worker, ou `APP_URL`/proxy errado. Garanta a mesma `APP_KEY` e `TRUSTED_PROXIES` correto.
- **`.env` do Asaas** → a chave pode conter `$`; no `.env` escape/entre aspas para o valor
  não ser interpolado.
- **Frontend "quebrado" após deploy** → provável `build:dev` em vez de `npm run build`.
- **"Acesso indisponível" no painel** → não é bug: é o estado do Gabinete (trial expirado /
  suspenso / pendente). Ver a máquina de estados de assinatura, não o código.
- **Variáveis novas no `.env`** ao subir features: Asaas, Mail, `FRONTEND_URL`, flags
  `INSIGHT_ATIVO` / `CAMPANHA_ATIVA`, `BUSCA_DRIVER`. Confira o `.env.example`.
