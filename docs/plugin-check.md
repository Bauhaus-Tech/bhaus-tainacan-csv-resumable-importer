# Plugin Check (PCP) — como rodar e manter o plugin pronto para o WordPress.org

O [Plugin Check](https://wordpress.org/plugins/plugin-check/) (PCP) é a ferramenta
**oficial** do WordPress que audita um plugin contra as diretrizes do WordPress.org
— as mesmas verificações que a equipe de revisão roda na submissão. Este documento
explica como ele está configurado aqui e, principalmente, **como rodá-lo
manualmente** no futuro.

## TL;DR

```bash
# Um comando, sem precisar de PHP/WordPress local — só Docker:
bin/plugin-check.sh
```

Esse é o caminho do dia a dia. O resto explica o que ele faz e as alternativas
manuais.

---

## O que checamos, e por que "o build"

O WordPress.org só enxerga os arquivos que vão no zip do plugin — ou seja, os
arquivos de runtime, **não** `bin/`, `.github/`, `docs/`, etc. Esses arquivos de
desenvolvimento estão listados no [`.distignore`](../.distignore) e são removidos
por [`bin/build-zip.sh`](../bin/build-zip.sh).

Por isso sempre rodamos o PCP contra o plugin **buildado**
(`build/csv-resumable-importer-for-tainacan/`), e não o repositório cru. Se apontar
o PCP para a raiz do repo, ele enche de falsos positivos como
`Hidden files are not permitted` (`.gitignore`) e
`GitHub workflow directory detected` (`.github`) — nada disso é realmente
distribuído.

---

## As três formas de execução

| Onde | Disparo | Arquivo |
|---|---|---|
| **Local** | `bin/plugin-check.sh` (manual) | [`bin/plugin-check.sh`](../bin/plugin-check.sh) + [`bin/plugin-check.compose.yml`](../bin/plugin-check.compose.yml) |
| **CI em todo push/PR** | automático | [`.github/workflows/plugin-check.yml`](../.github/workflows/plugin-check.yml) |
| **Gate de deploy** | automático, antes de publicar no WordPress.org | [`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml) chama o workflow acima |

As três checam a mesma coisa (o build), então um run local verde deve significar
um run de CI verde.

### 1. Local (recomendado) — `bin/plugin-check.sh`

Requer apenas **Docker + o plugin Compose**. Sem PHP, sem WordPress, nada instalado
na sua máquina.

```bash
bin/plugin-check.sh                          # tabela legível (padrão)
bin/plugin-check.sh --format=json            # saída para máquina
bin/plugin-check.sh --categories=plugin_repo # só as checagens do repositório WP.org
bin/plugin-check.sh --include-experimental   # inclui checagens experimentais
```

Qualquer argumento extra é repassado direto para `wp plugin check`. O que o script
faz, passo a passo:

1. Roda `bin/build-zip.sh` para produzir `build/csv-resumable-importer-for-tainacan/`.
2. Sobe containers descartáveis de **MariaDB + WordPress (mais recente)**.
3. Instala o WordPress e então instala & ativa o plugin **Plugin Check**.
4. Roda `wp plugin check csv-resumable-importer-for-tainacan` contra o build.
5. Derruba os containers (sempre, mesmo em falha — via `trap`).

Um resultado limpo imprime:

```
Success: Checks complete. No errors found.
```

### 2. CI em todo push / PR

O [`.github/workflows/plugin-check.yml`](../.github/workflows/plugin-check.yml)
roda em todo push para `main`, todo pull request e sob demanda
(**Actions → Plugin Check (PCP) → Run workflow**). Ele builda o plugin e roda a
[`wordpress/plugin-check-action`](https://github.com/WordPress/plugin-check-action)
oficial. O job **falha em erros**, então um check vermelho no PR significa "ainda
não dá para fazer merge".

### 3. Gate de deploy (antes de publicar no WordPress.org)

O [`.github/workflows/deploy.yml`](../.github/workflows/deploy.yml) roda quando você
publica um GitHub Release. O primeiro job dele chama o workflow do Plugin Check como
gate (`needs: plugin-check`); o deploy SVN só roda se o check passar. Assim, um
plugin com erros de PCP nunca é publicado automaticamente.

---

## 100% manual (sem scripts)

Se quiser rodar o PCP na mão — por exemplo, no **WordPress local + Docker** que você
já tem — os comandos canônicos são:

```bash
# Dentro de qualquer instalação WordPress funcionando (com WP-CLI disponível):
wp plugin install plugin-check --activate
wp plugin check csv-resumable-importer-for-tainacan
```

Observações ao usar o seu próprio site em vez dos containers descartáveis:

- Aponte a checagem para o plugin **buildado**, não o seu checkout de dev. Instale o
  zip gerado por `bin/build-zip.sh`, ou copie
  `build/csv-resumable-importer-for-tainacan/` para o `wp-content/plugins/` daquele
  site.
- Os resultados dependem do estado daquele site (outros plugins/temas ativos podem
  afetar algumas checagens). Os containers descartáveis existem justamente para
  evitar isso.
- Flags úteis: `wp plugin check --help`, `--format=json`,
  `--categories=general,plugin_repo`, `--severity=5`, `--include-experimental`.

### Ainda mais manual: com `wp-env`

Se preferir o ambiente de dev padrão do WordPress:

```bash
npm -g install @wordpress/env
wp-env start
wp-env run cli wp plugin install plugin-check --activate
wp-env run cli wp plugin check csv-resumable-importer-for-tainacan
```

---

## Lendo e corrigindo resultados

Cada achado tem um **tipo** (`ERROR` / `WARNING`), um **código de sniff** e uma
mensagem. O WordPress.org bloqueia a submissão em `ERROR`s; `WARNING`s são apenas
informativos.

Situações comuns neste plugin:

- **Operações diretas de arquivo** (`fopen`, `fclose`). O PCP prefere os métodos
  `WP_Filesystem`. Aqui a leitura do CSV é **streaming com `fseek()`** para um
  ponteiro salvo (retomada), e o `WP_Filesystem` não tem API de seek/streaming —
  carregar o arquivo inteiro na memória anularia justamente o propósito do plugin
  (importações grandes sem estourar memória/tempo). Por isso essas linhas levam um
  `// phpcs:ignore <código-de-sniff-exato> -- justificativa`.

  > ⚠️ **O código do sniff no `phpcs:ignore` precisa bater exatamente.** O PCP
  > reporta o código na saída (ex.:
  > `WordPress.WP.AlternativeFunctions.file_system_operations_fopen`). Um código
  > divergente silenciosamente não suprime o erro.

- **`post__not_in` (WordPressVIPMinimum)** — `WARNING` de performance (vira um
  `NOT IN` lento no SQL). Era advisory (não bloqueante), mas foi eliminado: em
  `bhaus_delete_previous_attachments()` o documento atual passou a ser excluído
  **em PHP** dentro do loop, em vez de via `post__not_in`.

- **`outdated_tested_upto_header`** — o `Tested up to:` do `readme.txt` está atrás
  da versão atual do WordPress. Faça o bump (e idealmente um smoke-test naquela
  versão; o `bin/plugin-check.sh` já carrega o plugin sob o WordPress mais recente).

---

## Checklist pré-submissão

Antes de publicar um release no WordPress.org, rode, nesta ordem:

```bash
bin/plugin-check.sh     # o PCP deve dizer "No errors found"
bin/build-zip.sh        # confira a lista de arquivos que serão distribuídos
```

Depois publique o GitHub Release — o gate de deploy roda o PCP de novo
automaticamente, como rede de segurança final.
