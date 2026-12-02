<?php
/**
 * Plugin Name:       AI Meta Generator
 * Description:       Generate SEO meta titles and descriptions with AI using your own API key (OpenRouter, DeepSeek, Anthropic, OpenAI or any OpenAI-compatible API). Saves to Yoast SEO, Rank Math, SEOPress, or outputs its own tags.
 * Version:           1.5.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       ai-meta-generator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AIMG_Plugin {

	const OPT        = 'aimg_settings';
	const VERSION    = '1.5.0';
	const BULK_LIMIT = 20;

	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'admin_menu' ] );
		add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
		add_action( 'admin_init', [ __CLASS__, 'register_bulk_actions' ] );
		add_action( 'admin_init', [ __CLASS__, 'register_columns' ] );
		add_action( 'quick_edit_custom_box', [ __CLASS__, 'quick_edit_box' ], 10, 3 );
		add_action( 'admin_init', [ __CLASS__, 'register_taxonomy_ui' ] );
		add_action( 'edited_term', [ __CLASS__, 'save_term_quick_edit' ], 99, 3 );
		add_action( 'save_post', [ __CLASS__, 'save_quick_edit' ], 99 );
		add_action( 'add_meta_boxes', [ __CLASS__, 'add_meta_box' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
		add_action( 'admin_notices', [ __CLASS__, 'bulk_notice' ] );
		add_action( 'wp_ajax_aimg_generate', [ __CLASS__, 'ajax_generate' ] );
		add_action( 'wp_ajax_aimg_save', [ __CLASS__, 'ajax_save' ] );
		add_action( 'wp_ajax_aimg_test', [ __CLASS__, 'ajax_test' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), [ __CLASS__, 'action_links' ] );

		// Front-end output, only used when no SEO plugin handles meta.
		add_filter( 'pre_get_document_title', [ __CLASS__, 'filter_title' ], 20 );
		add_action( 'wp_head', [ __CLASS__, 'print_description' ], 1 );
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ---------------------------------------------------------------- */

	public static function providers() {
		return [
			'openrouter' => [
				'label'    => 'OpenRouter',
				'endpoint' => 'https://openrouter.ai/api/v1/chat/completions',
				'model'    => 'deepseek/deepseek-chat',
				'format'   => 'openai',
			],
			'deepseek'   => [
				'label'    => 'DeepSeek',
				'endpoint' => 'https://api.deepseek.com/chat/completions',
				'model'    => 'deepseek-chat',
				'format'   => 'openai',
			],
			'anthropic'  => [
				'label'    => 'Anthropic (Claude)',
				'endpoint' => 'https://api.anthropic.com/v1/messages',
				'model'    => 'claude-haiku-5-5',
				'format'   => 'anthropic',
			],
			'openai'     => [
				'label'    => 'OpenAI',
				'endpoint' => 'https://api.openai.com/v1/chat/completions',
				'model'    => 'gpt-4o-mini',
				'format'   => 'openai',
			],
			'custom'     => [
				'label'    => 'Custom (OpenAI-compatible)',
				'endpoint' => '',
				'model'    => '',
				'format'   => 'openai',
			],
		];
	}

	public static function defaults() {
		return [
			'provider'        => 'openrouter',
			'api_key'         => '',
			'model'           => '',
			'custom_endpoint' => '',
			'title_max'       => 60,
			'desc_max'        => 155,
			'language'        => '',
			'instructions'    => '',
			'target'          => 'auto',
			'post_types'      => [ 'post', 'page' ],
			'taxonomies'      => [ 'category', 'post_tag', 'product_cat' ],
		];
	}

	public static function settings() {
		return wp_parse_args( (array) get_option( self::OPT, [] ), self::defaults() );
	}

	public static function register_settings() {
		register_setting( 'aimg', self::OPT, [ 'sanitize_callback' => [ __CLASS__, 'sanitize' ] ] );
	}

	public static function sanitize( $in ) {
		$in        = (array) $in;
		$old       = self::settings();
		$out       = self::defaults();
		$providers = self::providers();

		$out['provider'] = isset( $providers[ $in['provider'] ?? '' ] ) ? $in['provider'] : 'openrouter';

		// Empty key field = keep the saved key (the field is never pre-filled).
		$key            = trim( (string) ( $in['api_key'] ?? '' ) );
		$out['api_key'] = '' === $key ? $old['api_key'] : sanitize_text_field( $key );
		if ( ! empty( $in['clear_key'] ) ) {
			$out['api_key'] = '';
		}

		$out['model']           = sanitize_text_field( $in['model'] ?? '' );
		$out['custom_endpoint'] = esc_url_raw( $in['custom_endpoint'] ?? '' );
		$out['title_max']       = max( 30, min( 120, absint( $in['title_max'] ?? 60 ) ) );
		$out['desc_max']        = max( 70, min( 320, absint( $in['desc_max'] ?? 155 ) ) );
		$out['language']        = sanitize_text_field( $in['language'] ?? '' );
		$out['instructions']    = sanitize_textarea_field( $in['instructions'] ?? '' );
		$out['target']          = in_array( $in['target'] ?? '', [ 'auto', 'yoast', 'rankmath', 'seopress', 'own' ], true ) ? $in['target'] : 'auto';
		$out['post_types']      = array_values( array_filter( array_map( 'sanitize_key', (array) ( $in['post_types'] ?? [] ) ), 'post_type_exists' ) );
		$out['taxonomies']      = array_values( array_filter( array_map( 'sanitize_key', (array) ( $in['taxonomies'] ?? [] ) ), 'taxonomy_exists' ) );

		return $out;
	}

	public static function admin_menu() {
		add_options_page( 'AI Meta Generator', 'AI Meta Generator', 'manage_options', 'aimg', [ __CLASS__, 'settings_page' ] );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=aimg' ) ) . '">Settings</a>' );
		return $links;
	}

	public static function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s         = self::settings();
		$providers = self::providers();
		$name      = self::OPT;
		$detected  = self::target();
		$labels    = [ 'yoast' => 'Yoast SEO', 'rankmath' => 'Rank Math', 'seopress' => 'SEOPress', 'own' => 'This plugin (own tags)' ];
		?>
		<div class="wrap">
			<h1>AI Meta Generator</h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'aimg' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="aimg-provider">AI provider</label></th>
						<td>
							<select id="aimg-provider" name="<?php echo esc_attr( $name ); ?>[provider]">
								<?php foreach ( $providers as $id => $p ) : ?>
									<option value="<?php echo esc_attr( $id ); ?>" data-model="<?php echo esc_attr( $p['model'] ); ?>" <?php selected( $s['provider'], $id ); ?>><?php echo esc_html( $p['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr id="aimg-endpoint-row">
						<th><label for="aimg-endpoint">Custom endpoint</label></th>
						<td>
							<input id="aimg-endpoint" type="url" class="regular-text" name="<?php echo esc_attr( $name ); ?>[custom_endpoint]" value="<?php echo esc_attr( $s['custom_endpoint'] ); ?>" placeholder="https://api.example.com/v1/chat/completions">
							<p class="description">Any OpenAI-compatible chat completions URL (Groq, Together, Mistral, local LLM, etc.).</p>
						</td>
					</tr>
					<tr>
						<th><label for="aimg-key">API key</label></th>
						<td>
							<input id="aimg-key" type="password" class="regular-text" autocomplete="new-password" name="<?php echo esc_attr( $name ); ?>[api_key]" value=""
								placeholder="<?php echo $s['api_key'] ? esc_attr( 'Saved — ends in ' . substr( $s['api_key'], -4 ) ) : 'Paste your API key'; ?>">
							<?php if ( $s['api_key'] ) : ?>
								<label style="margin-left:8px"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[clear_key]" value="1"> Remove saved key</label>
							<?php endif; ?>
							<p class="description">Leave blank to keep the saved key. Stored in your WordPress database.</p>
						</td>
					</tr>
					<tr>
						<th><label for="aimg-model">Model</label></th>
						<td>
							<input id="aimg-model" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[model]" value="<?php echo esc_attr( $s['model'] ); ?>">
							<p class="description">Leave blank for the provider default shown in the box. For OpenRouter use IDs like <code>anthropic/claude-haiku-5-5</code> or <code>deepseek/deepseek-chat</code>.</p>
							<p><button type="button" class="button" id="aimg-test">Test connection</button> <span id="aimg-test-result"></span></p>
							<p class="description">Save settings first, then test.</p>
						</td>
					</tr>
					<tr>
						<th>Length limits</th>
						<td>
							Title max <input type="number" min="30" max="120" style="width:70px" name="<?php echo esc_attr( $name ); ?>[title_max]" value="<?php echo esc_attr( $s['title_max'] ); ?>"> chars
							&nbsp; Description max <input type="number" min="70" max="320" style="width:70px" name="<?php echo esc_attr( $name ); ?>[desc_max]" value="<?php echo esc_attr( $s['desc_max'] ); ?>"> chars
						</td>
					</tr>
					<tr>
						<th><label for="aimg-lang">Language</label></th>
						<td>
							<input id="aimg-lang" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[language]" value="<?php echo esc_attr( $s['language'] ); ?>" placeholder="Same as the content">
						</td>
					</tr>
					<tr>
						<th><label for="aimg-instr">Extra instructions</label></th>
						<td>
							<textarea id="aimg-instr" rows="4" class="large-text" name="<?php echo esc_attr( $name ); ?>[instructions]" placeholder="e.g. Mention free shipping in Bangladesh. Brand voice: friendly, confident. End titles with | BrandName"><?php echo esc_textarea( $s['instructions'] ); ?></textarea>
						</td>
					</tr>
					<tr>
						<th><label for="aimg-target">Save meta to</label></th>
						<td>
							<select id="aimg-target" name="<?php echo esc_attr( $name ); ?>[target]">
								<option value="auto" <?php selected( $s['target'], 'auto' ); ?>>Auto-detect</option>
								<option value="yoast" <?php selected( $s['target'], 'yoast' ); ?>>Yoast SEO</option>
								<option value="rankmath" <?php selected( $s['target'], 'rankmath' ); ?>>Rank Math</option>
								<option value="seopress" <?php selected( $s['target'], 'seopress' ); ?>>SEOPress</option>
								<option value="own" <?php selected( $s['target'], 'own' ); ?>>This plugin (outputs its own tags)</option>
							</select>
							<p class="description">Currently using: <strong><?php echo esc_html( $labels[ $detected ] ); ?></strong></p>
						</td>
					</tr>
					<tr>
						<th>Post types</th>
						<td>
							<?php foreach ( get_post_types( [ 'public' => true ], 'objects' ) as $pt ) : if ( 'attachment' === $pt->name ) { continue; } ?>
								<label style="margin-right:14px"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[post_types][]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, (array) $s['post_types'], true ) ); ?>> <?php echo esc_html( $pt->labels->singular_name ); ?></label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th>Taxonomies</th>
						<td>
							<?php foreach ( get_taxonomies( [ 'public' => true, 'show_ui' => true ], 'objects' ) as $tx ) : ?>
								<label style="margin-right:14px"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[taxonomies][]" value="<?php echo esc_attr( $tx->name ); ?>" <?php checked( in_array( $tx->name, (array) $s['taxonomies'], true ) ); ?>> <?php echo esc_html( $tx->labels->singular_name ); ?></label>
							<?php endforeach; ?>
							<p class="description">Categories, tags, product categories, etc.</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------
	 * SEO plugin targets
	 * ---------------------------------------------------------------- */

	public static function target() {
		$t = self::settings()['target'];
		if ( 'auto' !== $t ) {
			return $t;
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			return 'rankmath';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}
		return 'own';
	}

	public static function meta_keys( $target = null ) {
		switch ( $target ?: self::target() ) {
			case 'yoast':
				return [ '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ];
			case 'rankmath':
				return [ 'rank_math_title', 'rank_math_description' ];
			case 'seopress':
				return [ '_seopress_titles_title', '_seopress_titles_desc' ];
			default:
				return [ '_aimg_title', '_aimg_description' ];
		}
	}

	public static function get_meta( $post_id ) {
		list( $tk, $dk ) = self::meta_keys();
		return [
			'title'       => (string) get_post_meta( $post_id, $tk, true ),
			'description' => (string) get_post_meta( $post_id, $dk, true ),
		];
	}

	/**
	 * Save meta. Pass null for a field to leave it completely untouched.
	 */
	public static function save_meta( $post_id, $title, $desc ) {
		list( $tk, $dk ) = self::meta_keys();
		if ( null !== $title ) {
			$title = sanitize_text_field( $title );
			update_post_meta( $post_id, $tk, $title );
			update_post_meta( $post_id, '_aimg_title', $title ); // backup copy
		}
		if ( null !== $desc ) {
			$desc = sanitize_textarea_field( $desc );
			update_post_meta( $post_id, $dk, $desc );
			update_post_meta( $post_id, '_aimg_description', $desc ); // backup copy
		}
	}

	/** True when the field has a real saved value (not empty / whitespace). */
	private static function has_value( $v ) {
		return '' !== trim( wp_strip_all_tags( (string) $v ) );
	}

	/* ------------------------------------------------------------------
	 * AI
	 * ---------------------------------------------------------------- */

	public static function call_ai( $system, $user ) {
		$s         = self::settings();
		$providers = self::providers();
		$p         = $providers[ $s['provider'] ] ?? $providers['openrouter'];

		if ( empty( $s['api_key'] ) ) {
			return new WP_Error( 'aimg_no_key', 'No API key saved. Add one in Settings → AI Meta Generator.' );
		}

		$model    = $s['model'] ? $s['model'] : $p['model'];
		$endpoint = 'custom' === $s['provider'] ? $s['custom_endpoint'] : $p['endpoint'];

		if ( ! $endpoint ) {
			return new WP_Error( 'aimg_no_endpoint', 'No endpoint URL set for the custom provider.' );
		}
		if ( ! $model ) {
			return new WP_Error( 'aimg_no_model', 'No model set.' );
		}

		if ( 'anthropic' === $p['format'] ) {
			$headers = [
				'x-api-key'         => $s['api_key'],
				'anthropic-version' => '2023-06-01',
				'content-type'      => 'application/json',
			];
			$body    = [
				'model'      => $model,
				'max_tokens' => 2000,
				'system'     => $system,
				'messages'   => [ [ 'role' => 'user', 'content' => $user ] ],
			];
		} else {
			$headers = [
				'Authorization' => 'Bearer ' . $s['api_key'],
				'Content-Type'  => 'application/json',
			];
			if ( 'openrouter' === $s['provider'] ) {
				$headers['HTTP-Referer'] = home_url();
				$headers['X-Title']      = get_bloginfo( 'name' );
			}
			$body = [
				'model'       => $model,
				'max_tokens'  => 2000,
				'temperature' => 0.5,
				'messages'    => [
					[ 'role' => 'system', 'content' => $system ],
					[ 'role' => 'user', 'content' => $user ],
				],
			];
		}

		$res = wp_remote_post(
			$endpoint,
			[
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
				'timeout' => 60,
			]
		);

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$code = wp_remote_retrieve_response_code( $res );
		$raw  = wp_remote_retrieve_body( $res );
		$json = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = $json['error']['message'] ?? ( is_string( $json['error'] ?? null ) ? $json['error'] : substr( wp_strip_all_tags( $raw ), 0, 300 ) );
			return new WP_Error( 'aimg_api', sprintf( 'API error (%d): %s', $code, $msg ) );
		}

		if ( 'anthropic' === $p['format'] ) {
			$text = '';
			foreach ( (array) ( $json['content'] ?? [] ) as $block ) {
				if ( 'text' === ( $block['type'] ?? '' ) ) {
					$text .= $block['text'];
				}
			}
			$finish = (string) ( $json['stop_reason'] ?? '' );
		} else {
			$msg     = $json['choices'][0]['message'] ?? [];
			$content = $msg['content'] ?? '';
			// Some providers return content as an array of parts.
			if ( is_array( $content ) ) {
				$parts = '';
				foreach ( $content as $part ) {
					$parts .= is_array( $part ) ? (string) ( $part['text'] ?? '' ) : (string) $part;
				}
				$content = $parts;
			}
			$text   = (string) $content;
			$finish = (string) ( $json['choices'][0]['finish_reason'] ?? '' );
		}

		if ( '' === trim( (string) $text ) ) {
			if ( in_array( $finish, [ 'length', 'max_tokens' ], true ) ) {
				return new WP_Error( 'aimg_empty', 'The model used up its token limit while "thinking" and returned no answer. Pick a non-reasoning model (e.g. deepseek/deepseek-chat instead of deepseek-r1).' );
			}
			return new WP_Error( 'aimg_empty', 'The model returned an empty response. Try another model.' );
		}
		return $text;
	}

	/**
	 * Pull { title, description } out of whatever the model returned.
	 * Handles <think> blocks, code fences, extra text, smart quotes,
	 * alternative key names and slightly broken JSON.
	 */
	public static function parse_json( $text ) {
		$text = (string) $text;
		// Remove reasoning blocks (DeepSeek R1, Qwen, etc.).
		$text = preg_replace( '/<(think|thinking|reasoning)>.*?<\/\1>/is', '', $text );
		$text = preg_replace( '/^.*<\/(think|thinking|reasoning)>/is', '', $text );
		// Remove code fences.
		$text = preg_replace( '/```[a-zA-Z]*\s*/', '', $text );
		$text = trim( $text );

		// Try every balanced {...} block, last one first (the answer is usually last).
		$blocks = [];
		$len    = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			if ( '{' !== $text[ $i ] ) {
				continue;
			}
			$depth = 0;
			$in_str = false;
			for ( $j = $i; $j < $len; $j++ ) {
				$c = $text[ $j ];
				if ( $in_str ) {
					if ( '\\' === $c ) {
						$j++;
					} elseif ( '"' === $c ) {
						$in_str = false;
					}
					continue;
				}
				if ( '"' === $c ) {
					$in_str = true;
				} elseif ( '{' === $c ) {
					$depth++;
				} elseif ( '}' === $c ) {
					$depth--;
					if ( 0 === $depth ) {
						$blocks[] = substr( $text, $i, $j - $i + 1 );
						break;
					}
				}
			}
		}
		foreach ( array_reverse( $blocks ) as $block ) {
			foreach ( [ $block, self::repair_json( $block ) ] as $candidate ) {
				$data = json_decode( $candidate, true );
				if ( is_array( $data ) ) {
					$found = self::pick_fields( $data );
					if ( $found ) {
						return $found;
					}
				}
			}
		}

		// Last resort: grab "title": "..." and "description": "..." with a regex.
		$t = self::regex_field( $text, [ 'title', 'meta_title', 'metaTitle', 'seo_title' ] );
		$d = self::regex_field( $text, [ 'description', 'meta_description', 'metaDescription', 'seo_description' ] );
		if ( '' !== $t && '' !== $d ) {
			return [ 'title' => $t, 'description' => $d ];
		}

		// Plain-text answers like "Title: ...\nDescription: ...".
		if ( preg_match( '/(?:meta\s*)?title\s*[:\-]\s*(.+)/i', $text, $mt ) && preg_match( '/(?:meta\s*)?description\s*[:\-]\s*(.+)/i', $text, $md ) ) {
			return [ 'title' => trim( $mt[1], " *\"'" ), 'description' => trim( $md[1], " *\"'" ) ];
		}
		return null;
	}

	private static function pick_fields( $data ) {
		// Accept nested shapes like { "meta": { ... } }.
		if ( isset( $data['meta'] ) && is_array( $data['meta'] ) ) {
			$data = $data['meta'];
		}
		$lower = array_change_key_case( $data, CASE_LOWER );
		$t     = '';
		$d     = '';
		foreach ( [ 'title', 'meta_title', 'metatitle', 'seo_title', 'meta title' ] as $k ) {
			if ( ! empty( $lower[ $k ] ) && is_string( $lower[ $k ] ) ) {
				$t = $lower[ $k ];
				break;
			}
		}
		foreach ( [ 'description', 'meta_description', 'metadescription', 'seo_description', 'meta description', 'desc' ] as $k ) {
			if ( ! empty( $lower[ $k ] ) && is_string( $lower[ $k ] ) ) {
				$d = $lower[ $k ];
				break;
			}
		}
		return ( '' !== $t && '' !== $d ) ? [ 'title' => $t, 'description' => $d ] : null;
	}

	private static function repair_json( $s ) {
		// Smart quotes -> straight quotes, drop trailing commas, raw newlines in strings.
		$s = str_replace( [ "\u{201C}", "\u{201D}" ], '"', $s );
		$s = preg_replace( '/,\s*([}\]])/', '$1', $s );
		$s = str_replace( [ "\r\n", "\n", "\r" ], ' ', $s );
		return $s;
	}

	private static function regex_field( $text, $keys ) {
		foreach ( $keys as $k ) {
			if ( preg_match( '/["\']?' . preg_quote( $k, '/' ) . '["\']?\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/i', $text, $m ) ) {
				$v = json_decode( '"' . $m[1] . '"' );
				return is_string( $v ) ? $v : stripslashes( $m[1] );
			}
		}
		return '';
	}

	private static function fit( $str, $max ) {
		$str = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $str ) ), " \t\n\r\"'" );
		if ( mb_strlen( $str ) <= $max ) {
			return $str;
		}
		$cut   = mb_substr( $str, 0, $max );
		$space = mb_strrpos( $cut, ' ' );
		return rtrim( $space > $max * 0.6 ? mb_substr( $cut, 0, $space ) : $cut, ' ,;:-–|' );
	}

	/**
	 * @param int    $post_id
	 * @param string $focus   Optional focus keyword.
	 * @param array  $live    Optional unsaved editor data: title, content.
	 */
	public static function generate( $post_id, $focus = '', $live = [] ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'aimg_post', 'Post not found.' );
		}
		$s = self::settings();

		$title   = ! empty( $live['title'] ) ? $live['title'] : $post->post_title;
		$content = ! empty( $live['content'] ) ? $live['content'] : $post->post_content;
		$content = wp_strip_all_tags( strip_shortcodes( $content ) );
		$content = trim( preg_replace( '/\s+/', ' ', $content ) );
		$content = mb_substr( $content, 0, 6000 );
		$excerpt = trim( wp_strip_all_tags( $post->post_excerpt ) );

		if ( '' === $content && '' === trim( $title ) ) {
			return new WP_Error( 'aimg_empty_post', 'This post has no title or content yet. Write something first.' );
		}

		$pt_obj = get_post_type_object( $post->post_type );
		return self::run_generation(
			[
				'type'    => $pt_obj ? $pt_obj->labels->singular_name : $post->post_type,
				'title'   => $title,
				'excerpt' => $excerpt,
				'content' => $content,
			],
			$focus,
			$live
		);
	}

	/**
	 * Generate meta for a taxonomy term (category, tag, product category...).
	 */
	public static function generate_term( $term_id, $taxonomy, $focus = '', $live = [] ) {
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return new WP_Error( 'aimg_term', 'Term not found.' );
		}
		$tax_obj = get_taxonomy( $taxonomy );

		// Use the names of items in this term as context.
		$items = get_posts(
			[
				'post_type'      => $tax_obj ? $tax_obj->object_type : 'any',
				'posts_per_page' => 15,
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'tax_query'      => [ [ 'taxonomy' => $taxonomy, 'field' => 'term_id', 'terms' => $term_id ] ], // phpcs:ignore
			]
		);
		$names = array_map( 'get_the_title', $items );

		$parent = $term->parent ? get_term( $term->parent, $taxonomy ) : null;

		$content  = trim( wp_strip_all_tags( $term->description ) );
		$content .= $names ? "\nItems in this " . strtolower( $tax_obj ? $tax_obj->labels->singular_name : 'category' ) . ' (' . (int) $term->count . ' total): ' . implode( '; ', $names ) : '';
		if ( $parent && ! is_wp_error( $parent ) ) {
			$content .= "\nParent: " . $parent->name;
		}

		return self::run_generation(
			[
				'type'    => ( $tax_obj ? $tax_obj->labels->singular_name : 'Category' ) . ' archive page (lists many items)',
				'title'   => $term->name,
				'excerpt' => '',
				'content' => mb_substr( trim( $content ), 0, 6000 ),
			],
			$focus,
			$live
		);
	}

	private static function run_generation( $page, $focus = '', $live = [] ) {
		$s       = self::settings();
		$lang    = $s['language'] ? $s['language'] : 'the same language as the page content';
		$t_max   = (int) $s['title_max'];
		$d_max   = (int) $s['desc_max'];
		$d_min   = max( 70, $d_max - 35 );

		$system = 'You are an expert SEO copywriter. You write accurate, compelling meta titles and meta descriptions that earn clicks from search results. You respond with valid JSON only.';

		$rules   = [];
		$rules[] = "- Meta title: at most {$t_max} characters. Put the main keyword near the start. Specific and click-worthy.";
		$rules[] = "- Meta description: {$d_min}-{$d_max} characters. Explain the page's value in active voice and end with a soft call to action.";
		$rules[] = '- Only claim what the content supports. No clickbait, no ALL CAPS, no emojis, no surrounding quotes.';
		$rules[] = "- Write in {$lang}.";
		if ( $focus ) {
			$rules[] = '- Focus keyword: "' . $focus . '". Use it naturally in both.';
		}
		if ( $s['instructions'] ) {
			$rules[] = '- ' . $s['instructions'];
		}
		if ( ! empty( $live['keep_title'] ) ) {
			$rules[] = '- The page already has this meta title, which will be kept: "' . $live['keep_title'] . '". Write a description that complements it without repeating it word for word.';
		}
		if ( ! empty( $live['keep_desc'] ) ) {
			$rules[] = '- The page already has this meta description, which will be kept: "' . $live['keep_desc'] . '". Write a title that fits with it.';
		}

		$user  = "Write an SEO meta title and meta description for this web page.\n\nRules:\n" . implode( "\n", $rules );
		$user .= "\n\nReturn ONLY this JSON, nothing else:\n{\"title\": \"...\", \"description\": \"...\"}";
		$user .= "\n\n--- PAGE ---\nSite: " . get_bloginfo( 'name' );
		$user .= "\nType: " . $page['type'];
		$user .= "\nTitle: " . $page['title'];
		if ( $page['excerpt'] ) {
			$user .= "\nExcerpt: " . $page['excerpt'];
		}
		$user .= "\nContent: " . ( '' !== $page['content'] ? $page['content'] : '(none - use the title)' );

		$data = null;
		$text = '';
		for ( $attempt = 1; $attempt <= 2 && ! $data; $attempt++ ) {
			$prompt = $user;
			if ( $attempt > 1 ) {
				$prompt .= "\n\nIMPORTANT: Your previous reply could not be parsed. Reply with the JSON object only, starting with { and ending with }.";
			}
			$text = self::call_ai( $system, $prompt );
			if ( is_wp_error( $text ) ) {
				return $text;
			}
			$data = self::parse_json( $text );
		}
		if ( ! $data ) {
			$snippet = mb_substr( trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) ), 0, 160 );
			return new WP_Error( 'aimg_parse', 'Could not read the AI response after 2 tries. The model replied: "' . $snippet . '…" Try a different model.' );
		}

		return [
			'title'       => self::fit( $data['title'], $t_max ),
			'description' => self::fit( $data['description'], $d_max ),
		];
	}

	/* ------------------------------------------------------------------
	 * Editor meta box
	 * ---------------------------------------------------------------- */

	public static function add_meta_box() {
		foreach ( (array) self::settings()['post_types'] as $pt ) {
			add_meta_box( 'aimg-box', 'AI Meta Generator', [ __CLASS__, 'render_box' ], $pt, 'normal', 'high' );
		}
	}

	public static function render_box( $post ) {
		$m      = self::get_meta( $post->ID );
		$s      = self::settings();
		$labels = [ 'yoast' => 'Yoast SEO', 'rankmath' => 'Rank Math', 'seopress' => 'SEOPress', 'own' => 'this plugin' ];
		?>
		<div id="aimg-box-inner">
			<p>
				<label for="aimg-focus"><strong>Focus keyword</strong> (optional)</label><br>
				<input type="text" id="aimg-focus" class="widefat" placeholder="e.g. steel gate fabrication dhaka">
			</p>
			<p>
				<label for="aimg-title"><strong>Meta title</strong></label>
				<span class="aimg-count" data-for="aimg-title" data-max="<?php echo (int) $s['title_max']; ?>" style="float:right"></span><br>
				<input type="text" id="aimg-title" class="widefat" value="<?php echo esc_attr( $m['title'] ); ?>">
			</p>
			<p>
				<label for="aimg-desc"><strong>Meta description</strong></label>
				<span class="aimg-count" data-for="aimg-desc" data-max="<?php echo (int) $s['desc_max']; ?>" style="float:right"></span><br>
				<textarea id="aimg-desc" class="widefat" rows="3"><?php echo esc_textarea( $m['description'] ); ?></textarea>
			</p>
			<p>
				<span class="aimg-gen-buttons">
					<button type="button" class="button aimg-gen" data-mode="title">✨ Title</button>
					<button type="button" class="button aimg-gen" data-mode="description">✨ Description</button>
					<button type="button" class="button aimg-gen" data-mode="both">✨ Both</button>
				</span>
				<button type="button" class="button" id="aimg-save">Save meta</button>
				<span id="aimg-status" style="margin-left:8px"></span>
			</p>
			<p class="description">Saves to <strong><?php echo esc_html( $labels[ self::target() ] ); ?></strong>. Reload the editor afterwards if your SEO plugin's panel still shows old values.</p>
		</div>
		<?php
	}

	public static function enqueue( $hook ) {
		$s         = self::settings();
		$is_editor = in_array( $hook, [ 'post.php', 'post-new.php' ], true ) && in_array( get_current_screen()->post_type ?? '', (array) $s['post_types'], true );
		$is_page   = 'settings_page_aimg' === $hook;
		$is_list   = 'edit.php' === $hook && in_array( get_current_screen()->post_type ?? '', (array) $s['post_types'], true );
		$tax       = get_current_screen()->taxonomy ?? '';
		$is_terms  = in_array( $hook, [ 'edit-tags.php', 'term.php' ], true ) && in_array( $tax, (array) $s['taxonomies'], true );
		if ( ! $is_editor && ! $is_page && ! $is_list && ! $is_terms ) {
			return;
		}
		$deps = $is_list ? [ 'inline-edit-post' ] : ( 'edit-tags.php' === $hook && $is_terms ? [ 'inline-edit-tax' ] : [] );
		wp_enqueue_script( 'aimg-admin', plugins_url( 'assets/admin.js', __FILE__ ), $deps, self::VERSION, true );
		wp_localize_script(
			'aimg-admin',
			'AIMG',
			[
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'aimg' ),
				'postId'   => $is_editor ? (int) get_the_ID() : ( 'term.php' === $hook ? absint( $_GET['tag_ID'] ?? 0 ) : 0 ), // phpcs:ignore
				'taxonomy' => $is_terms ? $tax : '',
				'titleMax' => (int) $s['title_max'],
				'descMax'  => (int) $s['desc_max'],
			]
		);
	}

	/* ------------------------------------------------------------------
	 * AJAX
	 * ---------------------------------------------------------------- */

	private static function check_post_request() {
		check_ajax_referer( 'aimg', 'nonce' );
		$post_id = absint( $_POST['post_id'] ?? 0 );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( [ 'message' => 'You cannot edit this post.' ], 403 );
		}
		return $post_id;
	}

	/** Returns [ 'post'|'term', id, taxonomy ]. */
	private static function check_request() {
		check_ajax_referer( 'aimg', 'nonce' );
		$id = absint( $_POST['post_id'] ?? 0 );
		if ( 'term' === ( $_POST['object_type'] ?? '' ) ) {
			$tax = sanitize_key( $_POST['taxonomy'] ?? '' );
			if ( ! $id || ! taxonomy_exists( $tax ) || ! current_user_can( 'edit_term', $id ) ) {
				wp_send_json_error( [ 'message' => 'You cannot edit this term.' ], 403 );
			}
			return [ 'term', $id, $tax ];
		}
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( [ 'message' => 'You cannot edit this post.' ], 403 );
		}
		return [ 'post', $id, '' ];
	}

	public static function ajax_generate() {
		list( $obj, $post_id, $tax ) = self::check_request();
		$focus   = sanitize_text_field( wp_unslash( $_POST['focus'] ?? '' ) );
		$live    = [
			'title'   => sanitize_text_field( wp_unslash( $_POST['live_title'] ?? '' ) ),
			'content' => wp_kses_post( wp_unslash( $_POST['live_content'] ?? '' ) ),
		];
		$mode = sanitize_key( $_POST['mode'] ?? 'both' );
		if ( 'description' === $mode ) {
			$live['keep_title'] = sanitize_text_field( wp_unslash( $_POST['existing_title'] ?? '' ) );
		} elseif ( 'title' === $mode ) {
			$live['keep_desc'] = sanitize_textarea_field( wp_unslash( $_POST['existing_desc'] ?? '' ) );
		}
		$result  = 'term' === $obj ? self::generate_term( $post_id, $tax, $focus, $live ) : self::generate( $post_id, $focus, $live );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}
		wp_send_json_success( $result );
	}

	public static function ajax_save() {
		list( $obj, $id, $tax ) = self::check_request();
		$title = wp_unslash( $_POST['title'] ?? '' );
		$desc  = wp_unslash( $_POST['description'] ?? '' );
		if ( 'term' === $obj ) {
			self::save_term_meta( $id, $tax, $title, $desc );
		} else {
			self::save_meta( $id, $title, $desc );
		}
		wp_send_json_success( [ 'message' => 'Saved.' ] );
	}

	public static function ajax_test() {
		check_ajax_referer( 'aimg', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Not allowed.' ], 403 );
		}
		$text = self::call_ai( 'Reply with JSON only.', 'Return {"title":"ok","description":"ok"}' );
		if ( is_wp_error( $text ) ) {
			wp_send_json_error( [ 'message' => $text->get_error_message() ] );
		}
		wp_send_json_success( [ 'message' => 'Connected ✓ The model replied.' ] );
	}

	/* ------------------------------------------------------------------
	 * Bulk action on post list screens
	 * ---------------------------------------------------------------- */

	public static function register_bulk_actions() {
		foreach ( (array) self::settings()['post_types'] as $pt ) {
			add_filter( "bulk_actions-edit-{$pt}", [ __CLASS__, 'add_bulk_action' ] );
			add_filter( "handle_bulk_actions-edit-{$pt}", [ __CLASS__, 'handle_bulk_action' ], 10, 3 );
		}
	}

	public static function bulk_modes() {
		return [
			'aimg_bulk_both'  => 'AI meta: title + description',
			'aimg_bulk_title' => 'AI meta: title only',
			'aimg_bulk_desc'  => 'AI meta: description only',
		];
	}

	public static function add_bulk_action( $actions ) {
		return array_merge( $actions, self::bulk_modes() );
	}

	public static function handle_bulk_action( $redirect, $action, $ids ) {
		if ( ! isset( self::bulk_modes()[ $action ] ) ) {
			return $redirect;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}

		$want_title = in_array( $action, [ 'aimg_bulk_both', 'aimg_bulk_title' ], true );
		$want_desc  = in_array( $action, [ 'aimg_bulk_both', 'aimg_bulk_desc' ], true );

		$done    = 0;
		$skipped = 0;
		$failed  = 0;
		$error   = '';
		$ids     = array_map( 'absint', (array) $ids );
		$over    = max( 0, count( $ids ) - self::BULK_LIMIT );
		$ids     = array_slice( $ids, 0, self::BULK_LIMIT );

		foreach ( $ids as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				++$skipped;
				continue;
			}
			$m = self::get_meta( $id );

			// Decide which fields this post actually needs.
			// Bulk never overwrites: only empty fields are generated.
			$do_title = $want_title && ! self::has_value( $m['title'] );
			$do_desc  = $want_desc && ! self::has_value( $m['description'] );

			if ( ! $do_title && ! $do_desc ) {
				++$skipped;
				continue;
			}

			// Show the AI the field we keep, so the new one matches it.
			$ctx = [];
			if ( ! $do_title && self::has_value( $m['title'] ) ) {
				$ctx['keep_title'] = $m['title'];
			}
			if ( ! $do_desc && self::has_value( $m['description'] ) ) {
				$ctx['keep_desc'] = $m['description'];
			}

			$r = self::generate( $id, '', $ctx );
			if ( is_wp_error( $r ) ) {
				++$failed;
				$error = $r->get_error_message();
				if ( 'aimg_no_key' === $r->get_error_code() ) {
					break;
				}
				continue;
			}

			// Re-check just before saving, in case something filled it meanwhile.
			$fresh = self::get_meta( $id );
			self::save_meta(
				$id,
				( $do_title && ! self::has_value( $fresh['title'] ) ) ? $r['title'] : null,
				( $do_desc && ! self::has_value( $fresh['description'] ) ) ? $r['description'] : null
			);
			++$done;
		}

		$label = self::bulk_modes()[ $action ];
		set_transient( 'aimg_bulk_' . get_current_user_id(), compact( 'done', 'skipped', 'failed', 'error', 'over', 'label' ), 120 );
		return add_query_arg( 'aimg_bulk_done', 1, $redirect );
	}

	public static function bulk_notice() {
		if ( empty( $_GET['aimg_bulk_done'] ) ) {
			return;
		}
		$r = get_transient( 'aimg_bulk_' . get_current_user_id() );
		if ( ! $r ) {
			return;
		}
		delete_transient( 'aimg_bulk_' . get_current_user_id() );
		$class = $r['failed'] ? 'notice-warning' : 'notice-success';
		$msg   = sprintf(
			'%s — %d updated, %d skipped (already had meta), %d failed.',
			$r['label'] ?? 'AI Meta Generator',
			$r['done'],
			$r['skipped'],
			$r['failed']
		);
		if ( ! empty( $r['over'] ) ) {
			$msg .= sprintf( ' %d more selected posts were not processed (limit %d per run) — run it again for those.', $r['over'], self::BULK_LIMIT );
		}
		if ( $r['error'] ) {
			$msg .= ' Last error: ' . $r['error'];
		}
		printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', esc_attr( $class ), esc_html( $msg ) );
	}

	/* ------------------------------------------------------------------
	 * List column + Quick Edit
	 * ---------------------------------------------------------------- */

	public static function register_columns() {
		foreach ( (array) self::settings()['post_types'] as $pt ) {
			add_filter( "manage_{$pt}_posts_columns", [ __CLASS__, 'add_column' ] );
			add_action( "manage_{$pt}_posts_custom_column", [ __CLASS__, 'render_column' ], 10, 2 );
		}
	}

	public static function add_column( $cols ) {
		$cols['aimg_meta'] = 'AI Meta';
		return $cols;
	}

	public static function render_column( $col, $post_id ) {
		if ( 'aimg_meta' !== $col ) {
			return;
		}
		$m = self::get_meta( $post_id );
		printf(
			'<div class="aimg-data" hidden data-title="%s" data-desc="%s"></div>',
			esc_attr( $m['title'] ),
			esc_attr( $m['description'] )
		);
		if ( '' === $m['title'] && '' === $m['description'] ) {
			echo '<span style="color:#d63638">— missing —</span>';
			return;
		}
		echo '<strong>' . esc_html( $m['title'] ? wp_trim_words( $m['title'], 8 ) : '(no title)' ) . '</strong><br>';
		echo '<span style="color:#646970">' . esc_html( $m['description'] ? wp_trim_words( $m['description'], 12 ) : '(no description)' ) . '</span>';
	}

	public static function quick_edit_box( $column, $post_type, $taxonomy = '' ) {
		if ( 'aimg_meta' !== $column ) {
			return;
		}
		$s  = self::settings();
		$ok = 'edit-tags' === $post_type
			? in_array( $taxonomy, (array) $s['taxonomies'], true )
			: in_array( $post_type, (array) $s['post_types'], true );
		if ( ! $ok ) {
			return;
		}
		?>
		<fieldset class="inline-edit-col-left aimg-qe" style="clear:both;width:100%;max-width:900px">
			<div class="inline-edit-col">
				<span class="title" style="font-weight:600">AI Meta Generator</span>
				<?php wp_nonce_field( 'aimg_qe', 'aimg_qe_nonce', false ); ?>
				<label>
					<span class="title">Focus kw</span>
					<span class="input-text-wrap"><input type="text" class="aimg-qe-focus" placeholder="optional"></span>
				</label>
				<label>
					<span class="title">Meta title</span>
					<span class="input-text-wrap"><input type="text" name="aimg_title" class="aimg-qe-title"></span>
				</label>
				<div style="margin-left:6em"><small class="aimg-qe-count-title"></small></div>
				<label>
					<span class="title">Meta desc</span>
					<span class="input-text-wrap"><textarea name="aimg_description" class="aimg-qe-desc" rows="3" style="width:100%"></textarea></span>
				</label>
				<div style="margin-left:6em"><small class="aimg-qe-count-desc"></small></div>
				<p style="margin-left:6em">
					<span class="aimg-gen-buttons">
					<button type="button" class="button aimg-qe-gen" data-mode="title">✨ Title</button>
					<button type="button" class="button aimg-qe-gen" data-mode="description">✨ Description</button>
					<button type="button" class="button aimg-qe-gen" data-mode="both">✨ Both</button>
				</span>
					<span class="aimg-qe-status" style="margin-left:8px"></span>
				</p>
				<p class="description" style="margin-left:6em">Click <strong>Update</strong> below to save.</p>
			</div>
		</fieldset>
		<?php
	}

	public static function save_quick_edit( $post_id ) {
		if ( ! wp_doing_ajax() || 'inline-save' !== ( $_POST['action'] ?? '' ) ) {
			return;
		}
		if ( ! isset( $_POST['aimg_qe_nonce'], $_POST['aimg_title'], $_POST['aimg_description'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['aimg_qe_nonce'] ) ), 'aimg_qe' ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		self::save_meta( $post_id, wp_unslash( $_POST['aimg_title'] ), wp_unslash( $_POST['aimg_description'] ) );
	}

	/* ------------------------------------------------------------------
	 * Taxonomies (categories, tags, product categories...)
	 * ---------------------------------------------------------------- */

	public static function get_term_meta_values( $term_id, $taxonomy ) {
		if ( 'yoast' === self::target() ) {
			$all = get_option( 'wpseo_taxonomy_meta' );
			$m   = is_array( $all ) ? ( $all[ $taxonomy ][ $term_id ] ?? [] ) : [];
			return [
				'title'       => (string) ( $m['wpseo_title'] ?? '' ),
				'description' => (string) ( $m['wpseo_desc'] ?? '' ),
			];
		}
		list( $tk, $dk ) = self::meta_keys();
		return [
			'title'       => (string) get_term_meta( $term_id, $tk, true ),
			'description' => (string) get_term_meta( $term_id, $dk, true ),
		];
	}

	/** Pass null for a field to leave it untouched. */
	public static function save_term_meta( $term_id, $taxonomy, $title, $desc ) {
		$title = null === $title ? null : sanitize_text_field( $title );
		$desc  = null === $desc ? null : sanitize_textarea_field( $desc );

		if ( 'yoast' === self::target() ) {
			// Yoast keeps term SEO data in one option, not in term meta.
			$all = get_option( 'wpseo_taxonomy_meta' );
			$all = is_array( $all ) ? $all : [];
			if ( null !== $title ) {
				$all[ $taxonomy ][ $term_id ]['wpseo_title'] = $title;
			}
			if ( null !== $desc ) {
				$all[ $taxonomy ][ $term_id ]['wpseo_desc'] = $desc;
			}
			update_option( 'wpseo_taxonomy_meta', $all );
			self::refresh_yoast_term( $term_id );
		} else {
			list( $tk, $dk ) = self::meta_keys();
			if ( null !== $title ) {
				update_term_meta( $term_id, $tk, $title );
			}
			if ( null !== $desc ) {
				update_term_meta( $term_id, $dk, $desc );
			}
		}
		if ( null !== $title ) {
			update_term_meta( $term_id, '_aimg_title', $title );
		}
		if ( null !== $desc ) {
			update_term_meta( $term_id, '_aimg_description', $desc );
		}
	}

	/** Ask Yoast to rebuild its cached data for the term so the front end updates. */
	private static function refresh_yoast_term( $term_id ) {
		$cls = 'Yoast\WP\SEO\Integrations\Watchers\Indexable_Term_Watcher';
		if ( ! function_exists( 'YoastSEO' ) || ! class_exists( $cls ) ) {
			return;
		}
		try {
			$watcher = YoastSEO()->classes->get( $cls );
			if ( $watcher && method_exists( $watcher, 'build_indexable' ) ) {
				$watcher->build_indexable( $term_id );
			}
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Yoast will rebuild it on its own later.
		}
	}

	public static function register_taxonomy_ui() {
		foreach ( (array) self::settings()['taxonomies'] as $tax ) {
			if ( ! taxonomy_exists( $tax ) ) {
				continue;
			}
			add_filter( "manage_edit-{$tax}_columns", [ __CLASS__, 'add_column' ] );
			add_filter( "manage_{$tax}_custom_column", [ __CLASS__, 'render_term_column' ], 10, 3 );
			add_filter( "bulk_actions-edit-{$tax}", [ __CLASS__, 'add_bulk_action' ] );
			add_filter( "handle_bulk_actions-edit-{$tax}", [ __CLASS__, 'handle_term_bulk_action' ], 10, 3 );
			add_action( "{$tax}_edit_form", [ __CLASS__, 'render_term_box' ], 10, 2 );
		}
	}

	public static function render_term_column( $content, $column, $term_id ) {
		if ( 'aimg_meta' !== $column ) {
			return $content;
		}
		$tax = sanitize_key( $_REQUEST['taxonomy'] ?? '' ); // phpcs:ignore
		$m   = self::get_term_meta_values( $term_id, $tax );
		$out = sprintf( '<div class="aimg-data" hidden data-title="%s" data-desc="%s"></div>', esc_attr( $m['title'] ), esc_attr( $m['description'] ) );
		if ( '' === $m['title'] && '' === $m['description'] ) {
			return $out . '<span style="color:#d63638">— missing —</span>';
		}
		$out .= '<strong>' . esc_html( $m['title'] ? wp_trim_words( $m['title'], 8 ) : '(no title)' ) . '</strong><br>';
		$out .= '<span style="color:#646970">' . esc_html( $m['description'] ? wp_trim_words( $m['description'], 12 ) : '(no description)' ) . '</span>';
		return $out;
	}

	public static function render_term_box( $term, $taxonomy ) {
		$m      = self::get_term_meta_values( $term->term_id, $taxonomy );
		$s      = self::settings();
		$labels = [ 'yoast' => 'Yoast SEO', 'rankmath' => 'Rank Math', 'seopress' => 'SEOPress', 'own' => 'this plugin' ];
		?>
		<h2>AI Meta Generator</h2>
		<table class="form-table" role="presentation">
			<tr><th><label for="aimg-focus">Focus keyword</label></th>
				<td><input type="text" id="aimg-focus" class="regular-text" placeholder="optional"></td></tr>
			<tr><th><label for="aimg-title">Meta title</label></th>
				<td><input type="text" id="aimg-title" class="large-text" value="<?php echo esc_attr( $m['title'] ); ?>">
				<span class="aimg-count" data-for="aimg-title" data-max="<?php echo (int) $s['title_max']; ?>"></span></td></tr>
			<tr><th><label for="aimg-desc">Meta description</label></th>
				<td><textarea id="aimg-desc" class="large-text" rows="3"><?php echo esc_textarea( $m['description'] ); ?></textarea>
				<span class="aimg-count" data-for="aimg-desc" data-max="<?php echo (int) $s['desc_max']; ?>"></span></td></tr>
			<tr><th></th><td>
				<span class="aimg-gen-buttons">
					<button type="button" class="button aimg-gen" data-mode="title">✨ Title</button>
					<button type="button" class="button aimg-gen" data-mode="description">✨ Description</button>
					<button type="button" class="button aimg-gen" data-mode="both">✨ Both</button>
				</span>
				<button type="button" class="button" id="aimg-save">Save meta</button>
				<span id="aimg-status" style="margin-left:8px"></span>
				<p class="description">Saves to <strong><?php echo esc_html( $labels[ self::target() ] ); ?></strong> straight away. Reload the page to see it in your SEO plugin's fields before clicking Update.</p>
			</td></tr>
		</table>
		<?php
	}

	public static function save_term_quick_edit( $term_id, $tt_id, $taxonomy ) {
		if ( ! wp_doing_ajax() || 'inline-save-tax' !== ( $_POST['action'] ?? '' ) ) {
			return;
		}
		if ( ! isset( $_POST['aimg_qe_nonce'], $_POST['aimg_title'], $_POST['aimg_description'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['aimg_qe_nonce'] ) ), 'aimg_qe' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_term', $term_id ) || ! in_array( $taxonomy, (array) self::settings()['taxonomies'], true ) ) {
			return;
		}
		self::save_term_meta( $term_id, $taxonomy, wp_unslash( $_POST['aimg_title'] ), wp_unslash( $_POST['aimg_description'] ) );
	}

	public static function handle_term_bulk_action( $redirect, $action, $ids ) {
		if ( ! isset( self::bulk_modes()[ $action ] ) ) {
			return $redirect;
		}
		$tax = sanitize_key( $_REQUEST['taxonomy'] ?? '' ); // phpcs:ignore
		if ( ! taxonomy_exists( $tax ) ) {
			return $redirect;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}

		$want_title = in_array( $action, [ 'aimg_bulk_both', 'aimg_bulk_title' ], true );
		$want_desc  = in_array( $action, [ 'aimg_bulk_both', 'aimg_bulk_desc' ], true );
		$done       = 0;
		$skipped    = 0;
		$failed     = 0;
		$error      = '';
		$ids        = array_map( 'absint', (array) $ids );
		$over       = max( 0, count( $ids ) - self::BULK_LIMIT );
		$ids        = array_slice( $ids, 0, self::BULK_LIMIT );

		foreach ( $ids as $id ) {
			if ( ! current_user_can( 'edit_term', $id ) ) {
				++$skipped;
				continue;
			}
			$m        = self::get_term_meta_values( $id, $tax );
			$do_title = $want_title && ! self::has_value( $m['title'] );
			$do_desc  = $want_desc && ! self::has_value( $m['description'] );
			if ( ! $do_title && ! $do_desc ) {
				++$skipped;
				continue;
			}
			$ctx = [];
			if ( ! $do_title && self::has_value( $m['title'] ) ) {
				$ctx['keep_title'] = $m['title'];
			}
			if ( ! $do_desc && self::has_value( $m['description'] ) ) {
				$ctx['keep_desc'] = $m['description'];
			}
			$r = self::generate_term( $id, $tax, '', $ctx );
			if ( is_wp_error( $r ) ) {
				++$failed;
				$error = $r->get_error_message();
				if ( 'aimg_no_key' === $r->get_error_code() ) {
					break;
				}
				continue;
			}
			$fresh = self::get_term_meta_values( $id, $tax );
			self::save_term_meta(
				$id,
				$tax,
				( $do_title && ! self::has_value( $fresh['title'] ) ) ? $r['title'] : null,
				( $do_desc && ! self::has_value( $fresh['description'] ) ) ? $r['description'] : null
			);
			++$done;
		}

		$label = self::bulk_modes()[ $action ];
		set_transient( 'aimg_bulk_' . get_current_user_id(), compact( 'done', 'skipped', 'failed', 'error', 'over', 'label' ), 120 );
		return add_query_arg( 'aimg_bulk_done', 1, $redirect );
	}

	/* ------------------------------------------------------------------
	 * Front end (only when no SEO plugin is used)
	 * ---------------------------------------------------------------- */

	private static function front_meta( $key ) {
		if ( is_singular() ) {
			return get_post_meta( get_queried_object_id(), $key, true );
		}
		if ( is_category() || is_tag() || is_tax() ) {
			return get_term_meta( get_queried_object_id(), $key, true );
		}
		return '';
	}

	public static function filter_title( $title ) {
		if ( is_admin() || 'own' !== self::target() ) {
			return $title;
		}
		$t = self::front_meta( '_aimg_title' );
		return $t ? $t : $title;
	}

	public static function print_description() {
		if ( 'own' !== self::target() ) {
			return;
		}
		$d = self::front_meta( '_aimg_description' );
		if ( $d ) {
			echo '<meta name="description" content="' . esc_attr( $d ) . '">' . "\n";
		}
	}
}

AIMG_Plugin::init();
