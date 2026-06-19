<?php
/**
 * Importador CSV com processamento de anexos resumível.
 *
 * @package Bhaus\Tainacan
 */

namespace Bhaus\Tainacan;

use Tainacan\Entities;

defined( 'ABSPATH' ) || exit;

/**
 * CSV_Resumable
 *
 * Estende o importador CSV do Tainacan para processar os anexos
 * (coluna special_attachments) UM POR ITERAÇÃO do processo em segundo plano,
 * em vez de importar todos numa única chamada de after_inserted_item().
 *
 * Por que isso importa: o processo de fundo só verifica o limite leve de tempo
 * (~20s) ENTRE iterações de task(). O CSV original importa todos os anexos de um
 * item dentro de uma única iteração; um item com muitos arquivos roda por minutos
 * sem nenhuma checagem de tempo, estoura o max_execution_time (limite rígido do
 * PHP), o processo morre no meio sem persistir progresso e o healthcheck do cron
 * o reinicia do último checkpoint — recriando itens (duplicação).
 *
 * Enfileirando os anexos e processando um por iteração, o limite leve de 20s passa
 * a ser respeitado entre arquivos: o lote faz checkpoint regularmente e a
 * importação se torna retomável. Nenhum arquivo do núcleo do Tainacan é alterado.
 *
 * Limitações conhecidas (ver README):
 *  - Um único arquivo cujo processamento sozinho exceda o max_execution_time
 *    ainda falha (caso patológico).
 *  - Sem o checkpoint por iteração (que exigiria alterar o Background_Importer do
 *    núcleo), uma falha fatal dentro da mesma janela de 20s da criação do item /
 *    importação de anexos pode reprocessar o que foi feito desde o último
 *    checkpoint. A correção definitiva é o PR upstream no Tainacan.
 */
class CSV_Resumable extends \Tainacan\Importer\CSV {

	/**
	 * Itera sobre os itens da coleção, mas honra trabalho diferido (anexos)
	 * do item atual antes de avançar.
	 *
	 * Sobrescreve o método do núcleo porque a versão instalada do Tainacan não
	 * possui os ganchos de "trabalho pendente".
	 */
	public function process_collections() {

		$current_collection      = $this->get_current_collection();
		$collections             = $this->get_collections();
		$collection_definition   = isset( $collections[ $current_collection ] ) ? $collections[ $current_collection ] : false;
		$current_collection_item = $this->get_current_collection_item();

		// Continua processando os anexos pendentes do item atual, um por iteração,
		// antes de seguir para o próximo item.
		if ( $this->bhaus_has_pending_attachments() ) {
			if ( $this->bhaus_process_one_pending_attachment() ) {
				return $this->next_item();
			}
			return $this->bhaus_stay_on_current_item();
		}

		$this->add_log( 'Processing item ' . $current_collection_item );
		$processed_item = $this->process_item( $current_collection_item, $collection_definition );

		if ( $processed_item ) {
			if ( is_bool( $processed_item ) ) {
				return $this->next_item();
			}

			$this->add_log( 'Inserting item ' . $current_collection_item );
			$this->insert( $processed_item, $current_collection );

			// insert() chama after_inserted_item(), que pode ter enfileirado anexos.
			// Se houver, permanece neste item para processá-los um por iteração.
			if ( $this->bhaus_has_pending_attachments() ) {
				return $this->bhaus_stay_on_current_item();
			}
		} else {
			$this->add_error_log( 'failed on item ' . $current_collection_item );
		}

		return $this->next_item();
	}

	/**
	 * Após inserir o item, deixa o núcleo cuidar de documento/thumbnail/status/etc.,
	 * mas intercepta os anexos: em vez de importá-los inline, enfileira-os.
	 *
	 * Para impedir que o handle_attachment (privado) do núcleo importe tudo de uma
	 * vez, removemos temporariamente o attachment_index das options antes de
	 * delegar ao pai e o restauramos em seguida.
	 *
	 * @param Entities\Item $inserted_item    Item inserido.
	 * @param int           $collection_index Índice da coleção.
	 */
	public function after_inserted_item( $inserted_item, $collection_index ) {

		$options          = $this->get_options();
		$attachment_index = isset( $options['attachment_index'] ) ? $options['attachment_index'] : '';
		// Mesma semântica de seleção de coluna do núcleo (!empty).
		$has_attachments = ! empty( $attachment_index );

		if ( $has_attachments ) {
			$without_attachments = $options;
			unset( $without_attachments['attachment_index'] );
			$this->set_options( $without_attachments );
		}

		parent::after_inserted_item( $inserted_item, $collection_index );

		if ( $has_attachments ) {
			$this->set_options( $options ); // Restaura as options originais.
			$this->bhaus_queue_attachments( $attachment_index, $inserted_item );
		}
	}

	/**
	 * Há anexos pendentes para o item atual?
	 *
	 * @return bool
	 */
	private function bhaus_has_pending_attachments() {
		$pending = $this->get_transient( 'bhaus_pending_attachments' );
		return is_array( $pending ) && ! empty( $pending );
	}

	/**
	 * Processa exatamente um anexo pendente.
	 *
	 * Remove o anexo da fila e atualiza o transient antes de importar. Combinado ao
	 * checkpoint de ~20s do núcleo (único momento em que o estado é gravado no banco),
	 * isso REDUZ a janela de reimportação em caso de falha, mas não a elimina: como a
	 * persistência só vai ao banco no limite de tempo do laço handle(), um fatal entre
	 * a importação e o próximo checkpoint pode reprocessar o que foi feito desde o
	 * último checkpoint (ver "Limitações conhecidas" no README). A eliminação completa
	 * exigiria um checkpoint por iteração no Background_Importer do núcleo.
	 *
	 * @return bool true quando não restam anexos pendentes (pode avançar de item).
	 */
	private function bhaus_process_one_pending_attachment() {
		$pending = $this->get_transient( 'bhaus_pending_attachments' );
		if ( ! is_array( $pending ) || empty( $pending ) ) {
			$this->bhaus_clear_pending();
			return true;
		}

		$item_id = $this->get_transient( 'bhaus_pending_item_id' );
		$item    = is_numeric( $item_id )
			? \Tainacan\Repositories\Items::get_instance()->fetch( (int) $item_id )
			: null;

		if ( ! ( $item instanceof Entities\Item ) ) {
			$this->add_error_log( 'Item ' . $item_id . ' não encontrado; ignorando ' . count( $pending ) . ' anexo(s) pendente(s).' );
			$this->bhaus_clear_pending();
			return true;
		}

		$attachment = array_shift( $pending );
		if ( empty( $pending ) ) {
			$this->bhaus_clear_pending();
		} else {
			$this->add_transient( 'bhaus_pending_attachments', $pending );
		}

		$this->bhaus_import_single_attachment( $attachment, $item );

		return empty( $pending );
	}

	/**
	 * Valor que mantém run() no passo/item atual sem avançar.
	 *
	 * run() trata qualquer retorno numérico estritamente positivo como
	 * "permaneça neste passo"; o valor só alimenta o contador de progresso.
	 *
	 * @return int
	 */
	private function bhaus_stay_on_current_item() {
		$count = $this->get_in_step_count();
		return ( is_numeric( $count ) && $count > 0 ) ? $count : 1;
	}

	/**
	 * Enfileira os anexos do item recém-inserido, lendo a linha atual do CSV.
	 *
	 * @param int|string    $attachment_index Índice da coluna de anexos.
	 * @param Entities\Item $inserted_item     Item inserido.
	 */
	private function bhaus_queue_attachments( $attachment_index, $inserted_item ) {
		if ( ! ( $inserted_item instanceof Entities\Item ) ) {
			return;
		}

		$values = $this->bhaus_read_current_row();
		if ( ! is_array( $values ) || ! isset( $values[ $attachment_index ] ) ) {
			return;
		}

		// Mesma semântica de descarte do núcleo (handle_attachment usa empty()):
		// valores vazios — e, por consistência com o stock, a string "0" — são
		// ignorados. Sem trim, igual ao núcleo.
		$attachments = array_values(
			array_filter(
				explode( $this->get_option( 'multivalued_delimiter' ), $values[ $attachment_index ] ),
				function ( $a ) {
					return ! empty( $a );
				}
			)
		);

		if ( empty( $attachments ) ) {
			return;
		}

		// REPLACE: remove os anexos anteriores UMA única vez, antes de importar os novos.
		if ( 'REPLACE' === $this->get_option( 'attachment_operation_type' ) ) {
			$this->add_log( 'Attachment REPLACE: removendo anexos anteriores antes de importar os novos' );
			$this->bhaus_delete_previous_attachments( $inserted_item->get_id(), $inserted_item->get_document() );
		}

		$this->add_transient( 'bhaus_pending_attachments', $attachments );
		$this->add_transient( 'bhaus_pending_item_id', $inserted_item->get_id() );
		$this->add_log( 'Enfileirados ' . count( $attachments ) . ' anexo(s) para o item ' . $inserted_item->get_id() );
	}

	/**
	 * Importa um único anexo (de URL ou do servidor), replicando o handle_attachment
	 * do núcleo para um arquivo.
	 *
	 * @param string        $attachment Caminho/URL do anexo.
	 * @param Entities\Item $item       Item ao qual anexar.
	 */
	private function bhaus_import_single_attachment( $attachment, $item ) {
		// Guarda redundante (a fila já filtra vazios), mas com a mesma semântica
		// empty() do núcleo.
		if ( empty( $attachment ) ) {
			return;
		}
		$attachment = (string) $attachment;

		$media      = \Tainacan\Media::get_instance();
		$items_repo = \Tainacan\Repositories\Items::get_instance();
		$items_repo->disable_logs();

		$parsed = wp_parse_url( $attachment );
		if ( isset( $parsed['scheme'] ) ) {
			$id = $media->insert_attachment_from_url( $attachment, $item->get_id() );
			if ( ! $id ) {
				$this->add_error_log( 'Erro ao importar anexo da URL ' . $attachment );
			} else {
				$this->add_log( 'Anexo importado da URL ' . $attachment );
			}
		} else {
			$server_path = trailingslashit( $this->get_option( 'server_path' ) );
			$id          = $media->insert_attachment_from_file( $server_path . $attachment, $item->get_id() );
			if ( ! $id ) {
				$this->add_error_log( 'Erro ao importar anexo do servidor ' . $server_path . $attachment );
			} else {
				$this->add_log( 'Anexo importado do servidor ' . $attachment );
			}
		}

		$items_repo->enable_logs();
	}

	/**
	 * Remove os anexos anteriores do item (replica delete_previous_document_imgs do núcleo).
	 *
	 * @param int $item_id       ID do item.
	 * @param int $item_document ID do documento atual (preservado).
	 */
	private function bhaus_delete_previous_attachments( $item_id, $item_document ) {
		$args = array(
			'post_parent'    => $item_id,
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => -1,
		);
		$query       = new \WP_Query();
		$attachments = $query->query( $args );
		$item_document = (int) $item_document;
		foreach ( $attachments as $att ) {
			// Preserva o documento atual. Excluímos em PHP em vez de post__not_in
			// (que o WordPressVIPMinimum sinaliza como NOT IN lento no SQL); o
			// escopo é pequeno — apenas os anexos deste item.
			if ( (int) $att->ID === $item_document ) {
				continue;
			}
			$this->add_log( 'Removendo anexo [' . $att->ID . '] ' . $att->post_title );
			wp_delete_attachment( $att->ID, true );
		}
	}

	/**
	 * Lê a linha atual do CSV (a do item recém-inserido), usando o mesmo ponteiro
	 * que o núcleo grava (csv_last_pointer).
	 *
	 * @return array|false Valores da linha ou false em erro.
	 */
	private function bhaus_read_current_row() {
		if ( ! isset( $this->tmp_file ) || ! file_exists( $this->tmp_file ) ) {
			$this->add_error_log( 'Erro ao ler o arquivo CSV' );
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming read: we fseek() to a saved byte pointer and read a single CSV line; WP_Filesystem has no seek/streaming API.
		$handle = fopen( $this->tmp_file, 'r' );
		if ( false === $handle ) {
			$this->add_error_log( 'Erro ao abrir o arquivo CSV' );
			return false;
		}

		try {
			fseek( $handle, (int) $this->get_transient( 'csv_last_pointer' ) );

			$enclosure = $this->get_option( 'enclosure' );
			if ( $enclosure && strlen( $enclosure ) > 0 ) {
				$values = $this->bhaus_read_enclosed_line( $handle );
			} else {
				$values = fgetcsv( $handle, 0, $this->get_option( 'delimiter' ) );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the streaming CSV handle opened above.
			fclose( $handle );
		}

		return $values;
	}

	/**
	 * Lê uma linha delimitada por enclosure (replica handle_enclosure, privado no núcleo).
	 *
	 * @param resource $file Handle do arquivo.
	 * @return array
	 */
	private function bhaus_read_enclosed_line( &$file ) {
		$enclosure = $this->get_option( 'enclosure' );
		$delimiter = $this->get_option( 'delimiter' );

		$line  = trim( (string) fgets( $file ) );
		$start = substr( $line, 0, strlen( $enclosure ) );
		if ( $enclosure === $start ) {
			$line = substr( $line, strlen( $enclosure ) );
		}

		$end = substr( $line, strlen( $line ) - strlen( $enclosure ), strlen( $enclosure ) );
		if ( $enclosure === $end ) {
			$line = substr( $line, 0, strlen( $line ) - strlen( $enclosure ) );
		}

		$full_delimiter = $enclosure . $delimiter . $enclosure;
		return explode( $full_delimiter, $line );
	}

	/**
	 * Limpa o estado de anexos pendentes.
	 */
	private function bhaus_clear_pending() {
		$this->delete_transient( 'bhaus_pending_attachments' );
		$this->delete_transient( 'bhaus_pending_item_id' );
	}
}
