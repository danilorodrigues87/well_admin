# ARCHITECTURE.md — Well Eco Admin

> Leia este arquivo **antes** de alterar o código. Público: desenvolvedores e agentes de IA.

**Projeto:** `admin.well.eco`  
**Banco operacional:** `well_admin` (local e **produção VPS** — sistema em uso desde cutover 2026-09)  
**Banco legado:** `well_antigo` — **somente referência histórica / ETL** (não é a base de produção)  
**Stack:** PHP 8 MVC custom · MySQL InnoDB · Bootstrap 5 (SB Admin) · jQuery

### Produção e correção de dados

- **Cutover concluído:** painel antigo descontinuado; este repositório é o sistema oficial.
- Mudanças que afetem **dados já lançados em produção** devem ser tratadas **neste projeto**: migration SQL numerada (`database/migrations/`) e/ou script `database/scripts/repair_*.php` (dry-run + `--apply`), documentados em `docs/MIGRACAO_DADOS.md` e changelog abaixo.
- **Não** reimportar `well_antigo` sobre produção para “consertar” — corrigir in place no `well_admin` de produção (com backup).

---

## 1. Visão do produto

Multitenancy **preparado** (`operadoras` + `operadora_id`); MVP ativo só **Well id=1** (sem Painel Plataforma). Painel web para:

- **Administradores** — usuários, funções, módulos, cadastros
- **Gestores** — agendamentos, clientes, rotas
- **Coletores** — lançamento de coletas/MTR no browser

**Fase 2:** API REST `/api/v1` (app coletor FlutterFlow), SINIR emissão, banco PIX/boleto.

---

## 2. Bootstrap

| Peça | Onde |
|------|------|
| Entrada | `index.php` → `includes/app.php` |
| Autoload | Composer PSR-4: `App\` → `app/` |
| Env | `App\Common\Environment` → `.env` |
| DB | `App\Model\Db\Database` (PDO) |
| Views | `App\Utils\View` → `resources/view/**/*.html` |
| Rotas | `routes/admin.php` → `routes/admin/*` |
| Sessão | `App\Session\User\Login` — chave `well-eco-user` |

**Constante `URL`:** detectada em `includes/app.php` a partir do request + `.env`.

---

## 3. RBAC (funções e módulos)

```
funcoes ── funcao_modulos ── modulos
   │
usuarios ── usuario_modulos (grant/revoke opcional)
```

- `ModuleGateHelper::podeAcessar($slug, $userSession)` — verifica acesso
- Função com `is_admin=1` → todos os módulos
- Menu lateral: `Admin\Page::getMenu()` filtra por `modulos` efetivos
- Rotas protegidas: `required-admin-login` + `required-module:{slug}`

**Registry de módulos:** `App\Common\SystemModules` (slug, label, link, ícone, grupo).

---

## 4. Camadas — regra de ouro

```
Controller Admin  ──┐
                    ├──► Service (Fase 2+) ──► Entity ──► MySQL
API (futuro)      ──┘
```

- **Controller:** HTTP, render view, JSON AJAX
- **Service:** regra de negócio — `App\Service\ColetaService` (coletas/MTR)
- **Entity:** queries PDO; sempre prepared statements em código novo
- **Nunca** duplicar lógica entre controllers

---

## 5. Segurança

- Senhas: `password_hash` / `password_verify` (bcrypt)
- Admin web: sessão PHP + **CSRF** (`CsrfHelper`) em todos POST
- SQL: prepared statements (`Database::execute($sql, $params)`)
- `.env` nunca no Git

---

## 6. Pastas

```
app/Http/              Router, Request, Response, Middleware
app/Controller/Admin/  Painel web
app/Controller/Autentication/
app/Common/            SystemModules, Environment, Helpers
app/Model/Entity/
app/Session/User/
database/migrations/   SQL numerado — aplicar via phpMyAdmin ou mysql CLI
resources/view/        Templates {{placeholder}}
storage/               Evidências, Inter, boletos (fora do Git; EasyPanel: bind mount)
docs/                  Documentação complementar
.cursor/rules/         Regras Cursor Agent
```

`App\Common\StoragePath` resolve a raiz (`STORAGE_PATH` opcional). Diagnóstico: `php database/scripts/storage_diagnose.php`.

---

## 7. Migrations

| Arquivo | Conteúdo |
|---------|----------|
| `001_rbac.sql` | funcoes, modulos, funcao_modulos, usuarios, usuario_modulos |
| `002_seed.sql` | Módulos, funções Admin/Coletor/Gestor, user admin |
| `003_cadastros.sql` | Clientes, tipos_residuos, veículos, rotas |
| `006_coletas.sql` | Coletas/MTR, snapshot, itens, evidências |
| `007_coletas_legacy_prep.sql` | Colunas ETL legado em coletas |
| `008_sinir.sql` | Colunas SINIR em coletas/tipos_residuos + tabela `sinir_envios` |
| `010_clientes_sinir_unidade.sql` | `clientes.sinir_cod_unidade` (gerador no portal MTR) |
| `011_inter_cobrancas.sql` | Cobranças BolePix emitidas via API Banco Inter |
| `012_faturas_inter.sql` | Competência, valor calculado, detalhes JSON, e-mail em `inter_cobrancas` |
| `013_config_sistema.sql` | Config global multa/juros (`config_sistema`) |
| `021_operadoras.sql` | Tabela `operadoras` (tenant); seed Well id=1 |
| `022_operadora_id_tenant.sql` | `operadora_id DEFAULT 1` em dados operacionais; `coleta_sequencia` por operadora |
| `023_operadora_config.sql` | Config por operadora (`operadora_config`) |
| `024_tipos_residuos_complementares.sql` | Tipos nacionais faltantes (agrotóxicos, efluentes, gorduras) |
| `025_cliente_usuarios.sql` | Login portal/API gerador (`cliente_usuarios`) |

Novas migrations: prefixo numérico crescente. Atualizar `docs/DATABASE.md`.

### Multitenancy (operadoras)

```
operadoras (id=1 Well) ── operadora_id ──► usuarios, clientes, coletas, rotas, planos…
App\Common\OperadoraScope::getOperadoraId()  — sessão ou default 1
App\Model\Entity\Operadora                   — branding, SINIR, defaults MTR por tenant
operadora_config                             — multa/juros e chaves editáveis (`OperadoraConfig` entity)
App\Model\Entity\OperadoraConfig             — get/set key-value por operadora_id
/painel/operadora                            — branding + transportador/destinador MTR (admin)
```

- **Catálogo compartilhado:** `tipos_residuos`, `residuo_classes`, `residuo_grupos` (sem `operadora_id`). Edição **somente no Painel Master/Plataforma** (futuro); no admin da operadora permanecem read-only / como estão hoje.
- **Painel Plataforma** (`/plataforma`, CRUD operadoras): postergado até operadora 2+.
- **Portal gerador:** `/gerador` (sessão `well-eco-gerador`) + API `/api/v1/gerador/*` (JWT `tipo=gerador`). Credenciais em `cliente_usuarios`; gestão no admin Clientes.
- Aplicar: `php database/scripts/apply_multitenancy_migrations.php` + `seed_operadora_well.php`.

### Integração SINIR

```
app/Common/SinirConfig.php          — leitura .env SINIR_*
app/Service/Sinir/
  SinirAuthService.php              — POST /token (Token API WS → acesso)
  SinirGateway.php                  — HTTP cURL para admin.sinir.gov.br
  SinirPayloadBuilder.php           — schema MMA/SIGOR → salvarManifestoLote
  SinirManifestoService.php         — emissão com token do **cliente gerador**
  SinirCredentialsResolver.php      — emissão→cliente; recebimento→destinador→operadora/.env
app/Common/SinirConfig.php          — operadoras.sinir_* + fallback .env (flags globais no .env)
  SinirRecebimentoService.php       — receberManifestoLote (MMA array) + PDF MTR (CDF light)
  SinirConsultaParser.php           — normaliza resposta retornaManifesto (legado + nacional)
  SinirTokenInspector.php           — extrai contexto interno do claim sub do JWT apiws (não é parCodigo)
  SinirCdfService.php               — emiteCDF nacional (listaManifesto, um certificado para vários MTRs) + downloadCertificado
  CdfLoteService.php                — /painel/cdf: período, liberar e reter MTR oficial e CDF no portal
  ColetaCdfService.php              — storage PDF portal gerador
  DmrService.php                    — agregação DMR por competência (`/painel/dmr`)
  RelatorioService.php              — coletas do financeiro e Resíduos gerados (`/painel/coletas/residuos`)
  SinirCatalogService.php           — listas SINIR + sugestão mapeamento tipos_residuos
  SinirService.php                  — badge, smoke test, reenvio
app/Model/Entity/SinirEnvio.php     — histórico de tentativas
```

Token do gerador: `clientes.sinir_integration_token` (admin Clientes + portal `/gerador/perfil`). Token Well no `.env` só para listas/recebimento/CDF. Doc: `docs/SINIR.md`.

### Integração Banco Inter + Faturamento

```
app/Common/InterConfig.php              — leitura .env INTER_*
app/Common/CobrancaConfig.php           — multa/juros (.env + config_sistema)
storage/inter/                          — certificado.crt, chave.key (fora do Git)
storage/boletos/                        — PDFs locais (fora do Git)
app/Service/Banco/BancoGatewayInterface.php
app/Service/Inter/
  InterGateway.php                      — HTTP cURL + mTLS
  InterAuthService.php                  — OAuth2 + cache token
  InterCobrancaService.php              — cobranca/v3 (emitir, consultar, cancelar)
  InterPayloadBuilder.php               — Cliente → payload API v3
  InterService.php                      — smoke test CLI
app/Service/FaturamentoService.php      — relatório competência, lote, enriquecer PDF/PIX
app/Service/PlanoCobrancaService.php    — valor plano + excedentes/mês
app/Service/MailService.php             — envio SMTP boleto
app/Controller/Admin/Pagamentos.php     — /painel/pagamentos
app/Model/Entity/InterCobranca.php
app/Model/Entity/ConfigSistema.php
```

Doc: `docs/INTER.md`. Smoke: `php database/scripts/inter_smoke_token.php`.

**Modelo financeiro SaaS (decisão):** todos os boletos/PIX são emitidos pela **conta Inter da Well** (único par de credenciais/mTLS). Valores ficam registrados por `operadora_id` + `cliente_id` em `inter_cobrancas`; a Well **repassa** às operadoras assinantes (processo manual ou automatizado futuro). Vantagens: sem tokens/certificados por tenant; possibilidade de **taxa por transação** na plataforma. Repasse e taxas: implementação futura (Painel Plataforma / financeiro scoped).

### Portal gerador

```
/gerador/login              — sessão PHP (cliente_usuarios)
/gerador                    — dashboard (coletas + boletos)
/gerador/coletas            — listagem e MTR (somente do cliente logado)
/gerador/relatorio          — resíduos da própria empresa, com PDF e planilha
/gerador/boletos            — cobranças Inter do cliente

/api/v1/gerador/login       — JWT tipo=gerador
/api/v1/gerador/me|coletas|boletos
```

`App\Service\GeradorAuthService`, `GeradorPortalService`, `GeradorScope`, `ClienteUsuario`.

---

## 8. Legado

Referência: `C:\xampp\htdocs\pjt\admin.well.antigo`  
Dump: `wellec99_app.sql` · Banco local: `well_antigo`

Não copiar código legado procedural — reimplementar via MVC + Services.

---

## 9. Aprimoramentos futuros

Itens decididos e **adiados**. Não implementar até o usuário pedir de novo.

### Ponto eletrônico REP-P (adiado em 2026-11-26)

Controle de jornada dos funcionários, com valor na fiscalização, no modelo **REP-P** da Portaria MTP nº 671/2021. Fica no admin PHP (`well_admin`, `operadora_id`). Não entra no portal do gerador nem no fluxo de coletas até a etapa do celular.

O código sozinho não torna o ponto válido. Antes do uso real são necessários o registro do programa no INPI (art. 91), certificado e-CNPJ ICP-Brasil da empresa desenvolvedora e o Atestado Técnico e Termo de Responsabilidade (art. 89). Até lá, comprovante e arquivos devem indicar que não servem para fiscalização.

Regras já fechadas para quando for feito:

- Relógio oficial é o do servidor (NTP). A hora do celular é só auxiliar.
- Marcação original não se altera e não se apaga. Ajuste, falta e banco de horas ficam no tratamento.
- Não bloquear horário nem exigir autorização para hora extra (art. 74). GPS pode anotar, não pode impedir a batida.
- NSR único por CNPJ do estabelecimento, começando em 1.
- Comprovante PDF (art. 79, assinatura PAdES) na hora da batida, com as últimas 48 horas disponíveis ao empregado.
- AFD com CRC-16/KERMIT e assinatura `.p7s` (CAdES). Espelho mensal (art. 84) e AEJ. Guarda mínima de 5 anos.
- Identificação por nome e CPF. Sem biometria nesta versão.
- O app de coletas só envia a batida numa etapa final. O livro fica no servidor.

Ordem, quando retomar: cadastro legal do estabelecimento e do funcionário, livro imutável, batida na web, comprovante, AFD, tratamento e espelho, AEJ, coletor no app, e só então INPI, certificado e atestado.

---

## 10. Changelog

| Data | Alteração |
|------|-----------|
| 2026-09-10 | Scaffold inicial: MVC, RBAC, login, dashboard |
| 2026-09-10 | Etapa 2: CRUDs cadastros + gestão usuários/funções/módulos |
| 2026-09-10 | Fix encoding UTF-8 (modulos); normalização resíduos (residuo_classes, residuo_grupos, FKs em tipos_residuos) |
| 2026-09-10 | Etapa 3: coletas/MTR — wizard coletor, listagem, agendamentos, ColetaService, migration 006 |
| 2026-09-10 | Etapa 4: evidências WebP — `EvidenceStorageService`, `docs/EVIDENCIAS.md`, script ETL download legado |
| 2026-09-10 | Etapa 5: ETL coletas legado — `007_coletas_legacy_prep.sql`, `LegacyPesoParser`, `etl_import_coletas.php` |
| 2026-09-11 | Branding Well (logo/favicon); Etapa 6: impressão MTR `/painel/coletas/mtr/{id}` |
| 2026-09-11 | Paginação compacta (`Pagination::renderNav`, janela ±3 estilo CTI) + filtros `.crud-filter` em todas as listagens CRUD |
| 2026-09-11 | Rotas: gestão de atribuições cliente×coletor em `/painel/rotas/atribuicoes/{id}` + lote sem coletor |
| 2026-09-11 | Fix filtros CRUD (`.crud-filters-row`), lançar coleta com paginação, soft-delete/ativo nos formulários |
| 2026-09-11 | Filtros estilo CTI (`#barra-filtros-lista`, debounce busca) + SweetAlert2 (desativar/sucesso/erro) |
| 2026-09-11 | Fix JS global `well-ajax.js`: ordem de scripts (`listagem` antes do init), filtros POST `acao=listar`, Swal em wizard/coletas/funções |
| 2026-09-11 | Etapa 7: Perfil (`/painel/perfil`) — dados + trocar senha via `PerfilService` |
| 2026-09-11 | Etapa 8: Dashboard KPIs via `DashboardService` |
| 2026-09-11 | Etapa 9: Relatórios coletas + export CSV via `RelatorioService` |
| 2026-09-11 | SINIR: teste auth — `/gettoken` desativado (ago/2026); novo fluxo Token API WS → `POST /token`; doc em `docs/SINIR.md` |
| 2026-09-11 | SINIR Fase A: migration `008_sinir`, services skeleton, códigos SINIR em tipos_residuos, badge na listagem coletas, smoke test CLI |
| 2026-09-11 | Planos: tabela `plano_itens` (saldo incluso + valor excedente/kg), import legado, `PlanoCobrancaService` |
| 2026-09-12 | API REST v1 app coletor: JWT, `routes/api.php`, controllers `App\Controller\Api\*`, `ApiAuthService`, `ColetaApiPresenter`, `docs/API.md` |
| 2026-09-12 | FlutterFlow Fase 2a: App State + API Calls (Login, Auth Me, Clientes) no projeto well-coletas-by2777; guia `docs/FLUTTERFLOW.md` |
| 2026-09-14 | SINIR Fase B: `SinirManifestoService`, envio em `ColetaService::finalizar()`, reenvio no painel, `clientes.sinir_cod_unidade` |
| 2026-09-14 | Branding Well Coletas: paleta Light/Dark em `panel-theme.css`, tema padrão `prefers-color-scheme`, doc `docs/BRANDING.md` |
| 2026-09-14 | API app coletor: login multi-módulo (`ApiAppModules`), RBAC por rota, `GET /dashboard/resumo`, `GET /agendamentos`, `GET/POST /perfil`, busca em `GET /coletas`; FF: App State RBAC, menu Home, páginas stub |
| 2026-09-15 | Banco Inter: `InterConfig`, services OAuth/cobrança, migration `011_inter_cobrancas`, certificados em `storage/inter/`, doc `docs/INTER.md` |
| 2026-09-15 | Pagamentos: `/painel/pagamentos` — faturamento mensal, lote Inter, multa/juros, PDF/PIX/e-mail; migrations `012`/`013` |
| 2026-09-15 | Fix `LegacyPesoParser`: peso legado `5.200 Kg` = 5,2 kg (não 5200); script `repair_legacy_peso.php` |
| 2026-09-15 | Clientes: migration `010` (sinir_cod_unidade), ViaCEP no cadastro; Planos: fix save (`acao=salvar`), IBAMA via `IbamaCodigoHelper`; normalização `XX.XX.XX` |
| 2026-09-15 | Planos: `plano_itens` só `tipo_residuo_id` (drop nome/cod_ibama), modal simplificado, cobrança por ID, `saldo_compartilhado` por valor excedente |
| 2026-09-15 | Fase 5 planos: drop `clientes.saldo_residuo` (migration `016`), agendamentos exibem saldo do plano; remove `coletas_mensais` do CRUD; webhook Inter `POST /api/v1/webhooks/inter/cobranca` |
| 2026-09-15 | Planos: `gera_credito` em `plano_itens` — recicláveis (papelão, alumínio) descontam mensalidade por kg coletado |
| 2026-09-15 | Backfill coletas legado: `TipoResiduoMatcher` + `ColetaItemLegacyResolver` (embalagem truncada, cliente/plano) + `audit_coleta_itens_tipo.php` — 100% `tipo_residuo_id` |
| 2026-09-15 | SINIR sync: `SinirCatalogService` + `sinir_sync_residuos.php` (listas API → códigos em `tipos_residuos`, `--dry-run`/`--csv`) |
| 2026-09-16 | Marca: `CompanyConfig` + `COMPANY_NAME` / `COMPANY_SHORT_NAME` no `.env` — e-mails e boletos usam Well S.A. / Well Soluções Ambientais (não "Well Eco") |
| 2026-09-16 | Pagamentos: sync status Inter + baixa manual na aba Cobranças emitidas; histórico paginado (20/página) e filtro status select |
| 2026-09-16 | Coleta wizard: fluxo em 2 passos — salvar rascunho (fotos/relatório) e depois Gerar MTR (rápido, sem reupload) |
| 2026-09-16 | Rotas Google Maps: geolocalização em `clientes`, `RotaScopeService` (RBAC rota/coletor), painel `/painel/rota-do-dia`, API `/rota-do-dia/*`, `GoogleMapsService` (Geocoding + Routes API) |
| 2026-09-17 | Fix crítico `RotaScopeService::paradasDoDiaQuery` (ordem de bind SQL no JOIN coletor); Rota do dia com seletor de data e empty state explicativo |
| 2026-09-17 | `GoogleMapsService`: resolve links `maps.app.goo.gl` (redirect + `!3d/!4d`); geocode automático ao carregar paradas na Rota do dia |
| 2026-09-17 | Maps: `GOOGLE_MAPS_SERVER_API_KEY` para Routes/Geocoding no PHP; Rota do dia usa SweetAlert2 nos erros |
| 2026-09-17 | Rotas R1: agendamento em lote por rota (`AgendamentoService::agendarRotaEmLote`), listagem com tenant, filtro `rota_id` na Rota do dia |
| 2026-09-17 | UI mobile-first admin: `panel-mobile.css` / `panel-mobile.js` (CRUD cards, modais, filtros, sidebar); dock coletor; login coletor → Rota do dia |
| 2026-09-18 | API app FF Fase 1: rota-do-dia (query data/coletor/rota), `POST parada-status`, `GET catalogos/coletores`, dashboard `graficos` + `paradas_hoje`, login `operadora_*`; `RotaDoDiaRequestContext`; doc `FLUTTERFLOW_APP_MATRIX.md` |
| 2026-09-17 | Rastreamento web: `frota_posicoes`, `rota_dia_parada_status` (035); `/painel/frota/mapa` + API frota; GPS na Rota do dia; PWA (`manifest.webmanifest`, `/sw.js`) |
| 2026-09-16 | Funcionários/Usuários: ação `resetar_senha` — botão chave na listagem redefine senha para `12345678` (hash via `password_hash`) |
| 2026-09-16 | Coletas: `data_recebimento` obrigatória para gerar MTR (rascunho pode ficar sem); doc `docs/MIGRACAO_DADOS.md`; script `repair_coletas_data_recebimento.php`; fallback no ETL |
| 2026-09-16 | Multitenancy Fase 3 (parcial): trait `TenantScoped` — entities clientes/coletas/rotas/planos/veículos/usuários/inter_cobrancas/rota_atribuicoes filtram `operadora_id`; services Dashboard, RotaScope, Relatorio, PlanoCobranca, RotaDoDia |
| 2026-09-16 | Multitenancy Fase 1: migrations `021`–`024`, `OperadoraScope`, `Operadora`, JWT `operadora_id`, ETL `--operadora-id`; catálogo SINIR revisado (58 tipos, 100% mapeados) |
| 2026-09-16 | Financeiro SaaS: boletos via conta Inter única Well + repasse futuro; catálogo resíduos editável só no master (futuro) |
| 2026-09-16 | Portal gerador Fase 6: migration `025`, `/gerador/*`, API `/api/v1/gerador/*`, CRUD acessos em Clientes |
| 2026-09-16 | Multitenancy Fase 4: `OperadoraConfig` entity, `CobrancaConfig`/`ColetaDefaults`/`CompanyConfig` por tenant; admin `/painel/operadora` |
| 2026-09-16 | Portal gerador refinado: badge portal em Clientes, `/gerador/perfil` (trocar senha), paginação coletas/boletos, filtro status, evidências na web |
| 2026-09-16 | UI portal gerador: template padrão admin (sidebar, tema dark/light, Chart.js), dashboard KPIs+gráficos, detalhe coleta/boleto, datas BR, valor cobrado = admin |
| 2026-09-16 | Dashboard admin: KPIs visuais + gráficos coletas/faturamento/status (Chart.js `dashboard-charts.js`) |
| 2026-09-16 | Suporte/termos/ajuda/contratos: migrations `027`–`033`; tickets `/painel/suporte`; ajuda `/painel/ajuda`; termos aceite admin+gerador; `/privacidade`; contratos comerciais operadora↔cliente (`clientes_contratos`, assinatura portal gerador) |
| 2026-09-16 | UX contratos/ajuda: tickets ocultos do menu; Central de ajuda com artigo por módulo (`034` + `seed_help_modulos.php`); `/painel/contratos` com listagem e criação; botão contrato em Clientes; preview em iframe |
| 2026-09-19 | Cutover: `purge_coletas_mtr_teste.php` + seção 14 em `docs/MIGRACAO_DADOS.md` (MTR teste vs legado) |
| 2026-09-15 | Coleta wizard: motorista = select de coletores (bloqueado para função Coletor); Tom Select nos resíduos; modal loading na finalização; SINIR não bloqueia HTTP |
| 2026-09-21 | Dashboard admin: KPIs e gráficos principais clicáveis (RBAC por módulo); listagens CRUD aplicam filtros via query string (`well-ajax.js`) |
| 2026-09-21 | Rotas: só cliente×rota (sem coletor em `rota_atribuicoes`); `RotaScopeService` + KPI `clientes_em_rotas`; migration `037`; coletor escolhe coleta (`coletas.coletor_id`) |
| 2026-09-21 | Agendamento portal gerador: `coleta_solicitacoes` (`038`), cota plano (`039` + CRUD planos); `ColetaSolicitacaoService` (48h, mês civil/trimestre); fila em Agendamentos; `/gerador/agendamentos`; API `/api/v1/gerador/coleta-solicitacoes`; extras em Pagamentos; `repair_proxima_coleta.php` |
| 2026-09-21 | MTR pós-SINIR: `finalizar()` sem `numero_mtr` com SINIR ativo; número gravado no sucesso do manifesto; `ColetaMtrHelper`; wizard “Finalizar coleta”; portal gerador exibe próxima coleta agendada |
| 2026-09-21 | Legado SINIR: migration `040` / `repair_sinir_legado.php`; `legacy_manifesto` na entity; import ETL trata MTR legado como válido |
| 2026-09-21 | **Cutover em produção:** migração projeto antigo → admin novo concluída; doc operação pós-cutover em `MIGRACAO_DADOS.md` §15 |
| 2026-09-21 | P0 SINIR: cancelar/consultar manifesto no painel Coletas; `sinir_status=cancelado` (`041`); `well-url.js` + `coletas-sinir.js` |
| 2026-09-21 | P0 e-mail gerador: `GeradorNotificacaoService` (agendamento aprovado/recusado, MTR SINIR); `docs/MAIL_VPS.md`; `mail_smoke_test.php` |
| 2026-09-22 | Impressão relatório/MTR em qualquer fase (rascunho ou finalizada): `ColetaMtrHelper::podeImprimirRelatorio`; wizard + listagem Coletas |
| 2026-09-22 | Coletas Fase 1: `transportadoras`/`destinadores` (SINIR unidade + token por transportadora); `numero_relatorio` vs MTR; wizard 4 etapas; finalizar só relatório; **Gerar MTR** sob demanda (`042`); `SinirCredentialsResolver` |
| 2026-09-22 | Coletas Fase 2: tratamento na etapa destinador; `clientes.exige_mtr` (`045`); precheck SINIR + modal checklist; filtros MTR na listagem; coletor → `transportadora_id` em usuários |
| 2026-09-22 | Coletas Fase 3: `receberManifestoLote` + `sinir_recebido_em`; PDF MTR SINIR / upload manual (`046`, `ColetaCdfService`); download `/gerador/coletas/{id}/cdf` |
| 2026-09-22 | Coletas Fase 4: CDF oficial `emiteCDF` + `buscaPdfCdf` (`047`, `SinirCdfService`); DMR apoio por competência (`048`, `/painel/dmr`) |
| 2026-09-22 | CRUD Planos: cota de coletas com regra “todo mês” vs “bloco de meses”, resumo em linguagem clara (`crud-planos.js`) |
| 2026-09-22 | Rota do dia: remove seletor de coletor no painel; gestor usa escopo admin + ordem/status do usuário logado; JSON de erro em `paradas` |
| 2026-09-23 | `docs/MAIL_VPS.md`: Brevo (SMTP key) + ImprovMX (MX/SPF); boletos não dependem de `MAIL_NOTIFICATIONS_ENABLED` |
| 2026-09-29 | Contratos dinâmicos: migration `049`, `ContractType` + `ContratoModeloCatalog`, `ContratoDocumentFactory` / `ContratoRenderService`, template `resources/view/contratos/document.html`; plano → modelo (8 tipos); qualificação cliente (CPF/RG/cargo); doc `docs/CONTRATOS.md` |
| 2026-09-29 | Contratos completos DB: migration `050` (`contrato_modelos`, snapshot comercial, rescisão); `ContratoTemplateService` + seeds HTML; cobrança via `comercial_snapshot_json`; cancelar/rescindir no admin |
| 2026-09-30 | Contratos UX: wizard (plano → resíduos marcados → mensalidade → revisão); snapshot filtrado `ContratoComercialSnapshot::fromPlanoItensSelecionados`; listagem por status; painel cobrança/simulação na tela do contrato |
| 2026-09-30 | Contratos/faturamento: `primeira_competencia` no faturamento; badge e filtro «Só plano» em Pagamentos; bloco contrato no modal Clientes; `ContratoPreRequisitosService`; help `mod-contratos` atualizado |
| 2026-09-30 | API app: `GET /dashboard/resumo` estendido (`DashboardAppPresenter`) — KPIs alinhados ao admin Operação, `cards`, `atalhos`, `atividades`, gráfico `coletas_por_status` |
| 2026-09-30 | App FF: Dashboard layout deixado ao FF Design (manual); doc `docs/FLUTTERFLOW_DASHBOARD_BASICO.md`; limpeza dumps MCP em `storage/ff-yaml/` |
| 2026-09-29 | CRUD modelos (`ContratoModelos`), personalização contrato (`/editar`), seed derivado RECICLÁVEIS/RSS/PNEUS a partir de Classe I |
| 2026-09-29 | Operação coletas: Rota do dia / Lançar coleta por data (proxima_coleta ou urgente); coletor filtra rota; excluir rota/coleta rascunho; PDF relatório (`?print=1`); agendamento só via rota inteira (sem coleta avulsa) |
| 2026-09-29 | Dashboard admin: KPIs por módulo (coletas hoje, paradas hoje, financeiro competência, gráfico emitido vs recebido); coletor vê escopo próprio em coletas/MTR |
| 2026-10-01 | App FF: página **CollectionsList** (`Scaffold_dwij8cyv`) ligada a `GET /coletas` (busca, filtros status, paginação 15); doc `docs/FLUTTERFLOW_COLLECTIONS_LIST.md` |
| 2026-10-01 | App FF: CardCom4 navega diretamente para **CollectionDetail** com `coletaId`; detalhe ligado a `GET /coletas/{id}`. API passa a fornecer `resumo` pronto para UI e `itens[].quantidade_label` |
| 2026-10-01 | Custom functions do app FF recuperadas via API oficial (`/v2/updateProjectByYaml`) após corrupção pelo MCP; novo guia `docs/FLUTTERFLOW_MCP_GUIA.md` com armadilhas, formato dos arquivos e fluxo de trabalho |
| 2026-10-01 | CollectionDetail: ListView de todos os resíduos (`ColetaResiduoItem` + `parseColetaDetailItemsFromApi`); nomes truncados (`nome_label`) e quantidade compacta no presenter |
| 2026-10-01 | Relatório PDF via **Dompdf** (`ColetaRelatorioPdfService`): painel Baixar PDF (`/painel/coletas/mtr/{id}/pdf`), gerador e API `GET /coletas/{id}/pdf` — mesmo layout do HTML de impressão |
| 2026-10-02 | Cancelar coleta (painel + API + app CardCom4): `ColetaService::cancelar` para rascunho/finalizada; cancela MTR SINIR se `enviado`; filtro Canceladas na listagem; botão no detalhe/lista |
| 2026-10-02 | App RouteOfTheDay: chips horizontais para trocar rota (como select do web); API `GET /rota-do-dia/paradas` exige `rota_id` (lista vazia sem seleção); `mapPoints` preenchido — bind de markers no GoogleMap só no editor FF |
| 2026-10-02 | Rota do dia app: Otimizar abre Google Maps (`maps_dir_url` + `openRotaDirections` sem `canLaunchUrl`); coords float na API; parser de paradas aceita lat/lng string |
| 2026-10-03 | App RouteOfTheDay: Otimizar não abre Maps (só atualiza markers/`encodedPolyline`); Custom Widget `RotaMapPolyline` para polyline; mapa nativo com valueKey/centro dinâmico |
| 2026-10-03 | App RouteOfTheDay: fallback **Static Map** (`staticMapUrl` + `buildRotaStaticMapUrl`) porque markers do GoogleMap nativo falham no Test Mode; API passa a expor `static_map_url` em paradas/otimizar |
| 2026-10-03 | App RouteOfTheDay: Custom Widget `RotaMapPolyline` com pinos+polyline+coletor; `collectorLat/Lng`; Coletar→`POST /coletas`+CollectionDetail; `moveRotaParada`+`salvarRotaOrdem`; aceite mapa = Local Run (ver `FLUTTERFLOW_ROTA_DO_DIA_REBUILD.md`) |
| 2026-10-06 | Storage EasyPanel: `StoragePath` + `STORAGE_PATH`; evidências/assinatura/CDF/boletos/Inter no volume; Dockerfile GD+WebP; `storage_diagnose.php`; doc `EVIDENCIAS.md` |
| 2026-10-06 | Coleta com data anterior: `iniciarRascunho($dataColeta)` + filtro `data_referencia`; wizard edita data/hora; API `POST /coletas` aceita `data_coleta` |
| 2026-10-06 | Fix data “hoje” rejeitada (`createFromFormat` sem `!`); data futura até +1 ano; modal detalhe por etapas (gerador/transportador/destinador) + assinatura + evidências |
| 2026-10-06 | API wizard app: `GET /catalogos/transportadoras|destinadores`, `POST /coletas/{id}/relatorio` + `/assinatura`; PATCH transporte parcial (etapa 1 e/ou 4); presenter com FKs; smoke `api_coleta_wizard_smoke.php` |
| 2026-10-06 | `coletas.client_uuid` (migration `051`) + idempotência em `POST /coletas` (replay 200); gancho offline |
| 2026-10-08 | App FF **CollectionWizard**: RouteOfTheDay Coletar → `POST /coletas` + wizard; ON_INIT detalhe; Continuar etapa 1 `PATCH /transporte`; endpoints criar/transporte/catálogos/relatório; script `storage/ff_wizard_etapa_c/push_etapa_c.py` |
| 2026-10-08 | Wizard etapa 2: ListView resíduos (`ColetaResiduoItem.id`), add/remove API, catálogo tipos + parsers `wtipn01`/`wtipi01`; footer Continuar/Voltar por `currentStep`; script `storage/ff_wizard_etapa_d/push_etapa_d.py` |
| 2026-10-08 | Wizard etapa 3: `POST /relatorio` (texto) + banner ResumoOk; endpoint `wasg01` assinatura; fotos multipart ainda manuais/UI; script `storage/ff_wizard_etapa_e/push_etapa_e.py` |
| 2026-10-08 | Wizard etapa 4: catálogos destinador/tratamento; PATCH destinador; finalizar → CollectionDetail; cancelar → back; scripts `storage/ff_wizard_etapa_f/push_etapa_f.py` |
| 2026-10-08 | App FF: FAB → **NewCollectionClientSelection** (lista `GET /clientes/coleta` + `POST /coletas`) → Wizard; etapa 1 dropdowns/data/hora ligados aos catálogos; script `storage/ff_cliente_select/push_all.py` |
| 2026-10-08 | Painel Coletar em prod: erro genérico se falta `coletas.client_uuid` — mensagem aponta migration `051` / `apply_migration_051.php`; diag `diagnose_coleta_iniciar.php` |
| 2026-10-13 | SINIR MTR HTTP 400: mensagem da API no modal; IBAMA preserva `(*)`; placa/motorista com fallback; `dump_last_sinir_envio.php` |
| 2026-10-13 | SINIR gateway: desliga `Expect: 100-continue`, strip `null`, unidades int; debug `sinir_debug_salvar_manifesto.php`; detalhe mostra resposta bruta |
| 2026-10-13 | SINIR 400 Tomcat HTML: remove `Content-Length` duplicado no curl; modal escapa HTML; Classe I força IBAMA `(*)` |
| 2026-10-13 | SINIR gateway: remove `Expect:` (Tomcat 9 400); probe auth bearer/x-access-token/raw; CLI sem session |
| 2026-10-13 | SINIR apiws: `salvarManifestoLote` exige **array raiz**; resposta `erroNacional`/`respostaApiwsManifestoDTO`; alinha unidade ao JWT |
| 2026-10-13 | SINIR `erroNacional` sem mensagem: debug probe FEAM vs SIGOR; strip strings vazias; details com `jwt_unidade`/`unidades_enviadas` |
| 2026-10-13 | SINIR MMA/SIGOR: payload `listaManifestoResiduos`; dataExpedição ≥ hoje; bloqueia se JWT ≠ unidade gerador do cliente (token precisa ser de Gerador) |
| 2026-10-13 | SINIR: `clientes.sinir_integration_token` (052); emissão usa token do gerador; Well `.env` só recebimento/CDF; cadastro admin + portal gerador |
| 2026-10-13 | SINIR multitenancy: `destinadores.sinir_integration_token` (053); `forRecebimento`; `SinirConfig` lê `operadoras` com fallback `.env` |
| 2026-10-13 | SINIR UI: remove token da transportadora; tokens só em cliente/gerador e destinador; textos sem menção a `.env` |
| 2026-10-15 | SINIR pós-emissão: consulta `GET retornaManifesto/{nacional}` + `SinirConsultaParser`; recebimento array MMA; PDF `downloadManifesto` + consulta automática; `forConsulta`; modal receber editável; `sinir_debug_consulta_receber.php` |
| 2026-10-15 | SINIR pós-teste 11803: parser recursivo de situação; recebimento nacional usa DTO mínimo do manual; erros aninhados são exibidos; PDF somente `POST downloadManifesto`; cache-bust do JS do modal |
| 2026-10-15 | SINIR recebimento 11803: sincroniza itens com `GET retornaManifesto` antes do POST (ex.: `1 kg` normalizado pelo SINIR para `0,001 TON`); responsável do destinador obrigatório no modal |
| 2026-10-15 | SINIR PDF MTR: `Accept` próprio para PDF/octet-stream corrige Tomcat 406; botão renomeado para distinguir finalização operacional de recebimento pelo destinador |
| 2026-10-15 | SINIR detalhe: código de barras só é exibido quando a API o fornece; MTR nacional usa `manNumero` e baixa PDF sem depender desse campo |
| 2026-10-15 | SINIR responsável: recebimento e CDF usam automaticamente `destinadores.responsavel`; modais viraram confirmação sem campo manual e bloqueiam cadastro vazio |
| 2026-10-15 | SINIR erro de recebimento: preserva mensagens aninhadas de `objetoResposta` e orienta conferir o responsável selecionável da unidade destinadora no portal |
| 2026-10-15 | SINIR token destinador: contexto interno do JWT (ex. 728407) não é o `parCodigo` público (135551); removida comparação/bloqueio incorretos |
| 2026-10-15 | SINIR CDF nacional: `emiteCDF` com `listaManifesto`/`nomeResponsavel`/`parceiroDestinador` e PDF em `downloadCertificado`; o schema estadual (`listaMtr`) era rejeitado com mensagem genérica |
| 2026-10-15 | SINIR CDF: responsável técnico em `destinadores.sinir_responsavel_cdf` (`054`); na unidade 135551 o CDF usa `WIDMER TRINDADE DE BEM` e o recebimento continua `WIDMER TRINDADE` |
| 2026-10-15 | SINIR CDF: "Certificado criado com sucesso" grava o número (resposta ou consulta do MTR) e libera Baixar PDF CDF |
| 2026-10-15 | SINIR CDF já emitido: `consultaListaCdf` e `cdfNumero` do manifesto vinculam o certificado existente em vez de emitir outro |
| 2026-10-15 | Portal gerador: botão MTR oficial (`/gerador/coletas/{id}/mtr-oficial`) baixa o PDF do SINIR sem substituir o CDF já salvo |
| 2026-10-16 | Certificados (`/painel/cdf`, mesmo acesso de coletas): um CDF SINIR por gerador e período; MTR oficial e CDF no portal só após Liberar (`mtr_oficial_liberado_em`, `cdf_liberado_em`). A data de encerramento do lançamento não marca mais a coleta como recebida — isso fica no recebimento SINIR |
| 2026-10-24 | App de coletas: na Rota do Dia o rodapé copiado do início permanece. Filtros, mapa e paradas ficam no bloco expandido do meio, como nas outras telas |
| 2026-10-23 | App de coletas: a lista de veículos não lê o cartão do veículo em uso antes da resposta da API, evitando a tela vermelha no primeiro quadro |
| 2026-10-23 | App de coletas: o menu lateral abre em Início, Coletas, Rotas e Frota. O item da tela atual fica marcado e, se tocado de novo, só fecha a gaveta |
| 2026-10-23 | App de coletas: menu lateral virou o componente MenuLateral. O ícone do painel abre a gaveta; Início, Coletas, Rota do Dia, Frota e Sair estão ligados. Agendamentos, Clientes, Configurações e Meu Perfil ficam para quando as telas existirem |
| 2026-10-23 | App de coletas: tela Veículos (lista) e VeiculoDetalhe (assumir, km, abastecer, encerrar). Atalho no quarto item do início. A API continua no módulo `coleta_nova` |
| 2026-10-23 | API do app de veículos (`coleta_nova`): `GET /veiculos`, detalhe e `POST /veiculos/{id}/usar`, `/km`, `/abastecimentos`, `/encerrar`. O coletor só registra no veículo que ele mesmo assumiu. O catálogo do wizard passa a incluir situação e km |
| 2026-10-23 | Veículos no painel: situação (disponível, em uso, manutenção), km, abastecimento e manutenção na ficha. Histórico em `veiculo_usos`, `veiculo_km`, `veiculo_abastecimentos` e `veiculo_manutencoes` (`056`) |
| 2026-10-23 | App de coletas: `formataData`, `parseRotaIdsFromApi` e `paradaItemsToLatLngs` foram ajustadas para o analisador do FlutterFlow |
| 2026-10-21 | App de coletas: botão Imprimir do detalhe baixa o comprovante de 80 mm (`GET /coletas/{id}/comprovante`) e abre o compartilhamento do celular |
| 2026-10-21 | App de coletas: Compartilhar no card e no detalhe baixa o PDF do relatório com o token e abre o compartilhamento do celular |
| 2026-10-21 | Detalhe da coleta no app: toque na foto ou na assinatura abre a imagem em tela cheia |
| 2026-10-21 | Detalhe da coleta no app: fotos e assinatura passam a ser desenhadas na própria tela, com o token, sem depender do componente Image |
| 2026-10-21 | Detalhe da coleta no app: indicador enquanto carrega, fotos e assinatura baixadas com o token. Novo `GET /coletas/{id}/assinatura` |
| 2026-10-21 | Lista de coletas do app: o botão Filtrar volta para baixo do painel, na largura da tela |
| 2026-10-21 | Lista de coletas do app: a data escolhida entra na busca daquele toque, sem precisar de outro filtro |
| 2026-10-21 | Lista de coletas do app: cada botão de filtro e cada data disparam a busca com o valor recém-escolhido |
| 2026-10-21 | Lista de coletas do app: status, período, recebimento e MTR ficam atrás do botão Filtros. A data escolhida entra na requisição; o dia vale mesmo se vier com hora |
| 2026-10-21 | Lista de coletas do app: filtro do mês atual, recebimento e MTR iguais ao painel. A data do card sai em `dd/mm/aaaa HH:mm` |
| 2026-10-21 | Dashboard do app: atividades recentes trazem as 10 últimas coletas finalizadas, com data em `dd/mm/aaaa HH:mm` |
| 2026-10-21 | App de coletas: bloco Destinador grava destinador, tratamento, observação e data de encerramento. Concluir coleta finaliza o rascunho sem emitir MTR |
| 2026-10-21 | App de coletas: no card da lista, coleta finalizada mostra Gerar MTR (`POST /coletas/{id}/mtr`, mesma checagem do painel). Rascunho ou cancelada mostra Continuar e abre o editor |
| 2026-10-21 | Script `purge_coletas_canceladas_cliente.php` apaga coletas canceladas de um cliente, com resíduos, fotos e assinatura |
| 2026-10-20 | Relatório do rascunho grava texto e fotos sem exigir resíduo. Coleta sem observação não devolve mais `null` no campo |
| 2026-10-20 | App de coletas: ao reabrir o relatório, o texto volta no campo e o botão da foto já gravada muda de cor, sem mostrar a imagem. Texto vazio não apaga o relatório já salvo |
| 2026-10-20 | App de coletas: modal `SeletorRelatorio` grava texto e até 3 fotos em `POST /coletas/{id}/relatorio` (multipart). A coleta continua rascunho |
| 2026-10-20 | App de coletas: assinatura sai do modal de resíduos e abre em tela cheia (`AssinaturaColeta`), deitada, e grava o desenho em `POST /coletas/{id}/assinatura` |
| 2026-10-19 | PATCH transporte só grava destinador quando há destinador, data, tratamento ou observação. Campo vazio não abre mais a etapa do destinador |
| 2026-10-17 | App de coletas: a entrada de nova coleta e o Coletar da rota abrem `ColetaEditor`. O wizard antigo saiu da navegação |
| 2026-10-17 | API do app de coletas: `recebimento_label` passa a ser encerramento + situação SINIR. O rascunho não usa mais `situacao_recebimento` como recebimento |
| 2026-10-14 | Relatório coleta (impressão + PDF): seção **EVIDÊNCIAS** com fotos (`ColetaRelatorioPdfService` + `EvidenceStorageService::dataUriForEmbed`); impressão gerador usa `evidencia_img_url` → `/gerador/coletas/{id}/evidencias/{ordem}` (não `/storage/` admin) |
| 2026-10-15 | SINIR nacional: não tratar `manifestoCodigo` 0 / texto `ERRO:` como sucesso; evita fatal `uk_coletas_numero_mtr` ao gravar `numero_mtr=0` |
| 2026-10-15 | SINIR payload MMA: `greCodigo` + ONU (`marNumeroONU`, `marClasseRisco`, `marNomeEmbarque`) em itens `(*)`/RSS — padrão gre 4 e textos `NAO SE APLICA` |
| 2026-10-15 | MTR nacional (12 dígitos): gravar em `sinir_man_numero` apenas; não preencher `numero_mtr` int — evita overflow MySQL |
| 2026-11-26 | Ponto eletrônico REP-P adiado. Decisão e etapas em §9; não há tela, tabela nem API até nova pedido |
| 2026-11-26 | Operação: Coletas por cliente (`/painel/coletas/relatorio-cliente`). Finalizadas de um cliente, por mês e tipo de resíduo, período de um mês, vários meses ou um ano. CSV. A DMR não muda |
| 2026-11-26 | Menu: Coletas / MTR, Certificados e Coletas por cliente destacam só o item da tela aberta. O acesso continua no módulo coletas |
| 2026-11-26 | Coletas por cliente: resumo do período e detalhe mensal com classificação do resíduo, kg e toneladas |
| 2026-11-26 | A página virou Resíduos gerados (`/painel/coletas/residuos`). Padrão: todos os clientes, todos os resíduos e o mês atual. A tabela lista cada empresa e o total em kg |
| 2026-12-22 | Portal gerador: Relatório (`/gerador/relatorio`) com resumo por resíduo, detalhe mensal, classificação, kg e toneladas. PDF e planilha só da empresa logada |
