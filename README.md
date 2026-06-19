# CSV Resumable Importer for Tainacan

> Slug no WordPress.org: `csv-resumable-importer-for-tainacan` (= text domain).
> Repositório/pasta de dev e arquivo principal usam o nome curto interno
> `bhaus-tainacan-csv-resumable-importer`. Add-on independente da **Bauhaus
> Tech**, sem afiliação com o projeto Tainacan.

Plugin WordPress da **Bauhaus Tech** que adiciona ao [Tainacan](https://tainacan.org/)
um importador CSV cujo processamento de anexos é **resumível**: os arquivos da
coluna `special_attachments` são importados **um por iteração** do processo em
segundo plano, em vez de todos de uma vez.

Não altera nenhum arquivo do núcleo do Tainacan — registra um importador adicional
via o gancho `tainacan-register-importers`. Continua funcionando após atualizações
do Tainacan.

## O problema que ele resolve

Uma importação CSV em que um item possui muitos anexos (ex.: 150 imagens em
`special_attachments`) falha com:

```
PHP Fatal error: Maximum execution time of 360 seconds exceeded in
.../class-wp-image-editor-imagick.php
```

…e então **recomeça do início, duplicando itens**.

### Causa

O importador CSV do Tainacan importa **todos** os anexos de um item dentro de uma
única chamada de `after_inserted_item()` (um `foreach` síncrono sobre os 150
arquivos). Cada arquivo dispara `wp_generate_attachment_metadata()`, que gera as
miniaturas via Imagick — operação cara.

O processo em segundo plano do Tainacan só verifica o **limite leve de tempo (~20s)
ENTRE iterações** de `task()`. Como os 150 anexos rodam dentro de **uma única**
iteração, esse limite nunca é checado no meio do laço. O item sozinho ultrapassa o
`max_execution_time` (limite **rígido** do PHP, 360s no relato), o processo morre no
meio da `task()` **sem persistir progresso**, e o healthcheck do cron **redispara o
lote a partir do último checkpoint** — recriando itens já importados.

## A solução

Em vez de importar os anexos inline, o importador deste plugin:

1. **Enfileira** os caminhos/URLs dos anexos do item (em um transient serializado
   junto com o estado do processo).
2. Processa **um anexo por iteração** de `process_collections()`, permanecendo no
   item atual até a fila esvaziar.

Como cada anexo passa a ser uma iteração de `task()`, o limite leve de 20s volta a
ser respeitado **entre arquivos**: o lote faz checkpoint regularmente e a importação
se torna retomável. A idempotência é reforçada guardando o ID do item já criado
(`bhaus_pending_item_id`), de modo que uma retomada continua os anexos em vez de
recriar o item.

## Instalação

1. Instale via **Plugins → Adicionar novo → Enviar plugin** (recomendado), ou
   copie os arquivos do plugin para uma pasta
   `csv-resumable-importer-for-tainacan/` em `wp-content/plugins/`.
2. Ative **CSV Resumable Importer for Tainacan** em **Plugins**.
3. Requer o plugin **Tainacan** ativo.

## Uso

Em **Tainacan → Importadores**, escolha **“CSV (anexos resumíveis)”** em vez do CSV
padrão. As opções (delimitador, mapeamento, `server_path`, colunas especiais
`special_document` / `special_thumbnail` / `special_attachments[|APPEND|REPLACE]`)
são idênticas às do importador CSV nativo — este apenas troca a forma como os anexos
são processados.

## Limitações conhecidas

Estas limitações existem porque o plugin **não pode alterar o núcleo** do Tainacan:

- **Um único arquivo que sozinho exceda o `max_execution_time`** ainda falha. O
  plugin divide o trabalho **entre** arquivos, não dentro do processamento de um
  arquivo.
- **Sem checkpoint por iteração.** A persistência de progresso continua acontecendo
  no limite de 20s do laço `handle()` do núcleo (o plugin não tem como forçar um
  `update()` por iteração — isso exigiria alterar `Background_Importer::task()`).
  Logo, uma falha fatal **dentro da mesma janela de 20s** pode reprocessar o que foi
  feito desde o último checkpoint. Na prática isso é raro e de baixo impacto, pois o
  caso real (um item gigante rodando 360s em uma única `task()`) deixa de existir.

A **correção definitiva** é a alteração equivalente no próprio Tainacan (chunking +
checkpoint por iteração em `Background_Importer::task()`), recomendada como PR
upstream (GPLv3). Este plugin é a mitigação prática para ambientes onde não é
possível alterar o núcleo.

## Como funciona (técnico)

- `class CSV_Resumable extends \Tainacan\Importer\CSV`.
- Registrado com `class_name` iniciando por `\` (o `Importer_Handler` casa o objeto
  via `'\\' . get_class($object)`).
- `after_inserted_item()` remove temporariamente o `attachment_index` das options,
  delega ao núcleo (documento, thumbnail, status, etc.) e então enfileira os anexos
  relendo a linha atual do CSV (mesmo `csv_last_pointer` usado pelo núcleo).
- `process_collections()` é sobrescrito para drenar a fila de anexos um por
  iteração antes de avançar de item.
- Estado mantido em transients próprios (`bhaus_pending_attachments`,
  `bhaus_pending_item_id`) para não colidir com o núcleo.

## Desenvolvimento

```bash
bin/plugin-check.sh   # WordPress Plugin Check (PCP) oficial, via Docker
bin/build-zip.sh      # gera o zip distribuível
```

O mesmo Plugin Check roda automaticamente em todo push/PR e como gate antes de
publicar no WordPress.org. Veja **[docs/plugin-check.md](docs/plugin-check.md)**
para rodar manualmente (inclusive contra o seu WordPress local) e para ler/corrigir
os resultados.

## Licença

GPL-3.0-or-later. Tainacan é GPLv3; este plugin o estende e segue a mesma licença.
