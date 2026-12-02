<?php
/**
 * Dashboard page: launch editor, settings, edited pages, revisions, import/export.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MS_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_ms_settings', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_post_ms_reset', array( __CLASS__, 'handle_reset' ) );
		add_action( 'admin_post_ms_restore', array( __CLASS__, 'handle_restore' ) );
		add_action( 'admin_post_ms_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_ms_import', array( __CLASS__, 'handle_import' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( MS_Editor::editor_url() ) . '">' . esc_html__( 'Open Editor', 'motion-studio' ) . '</a>' );
		return $links;
	}

	public static function menu() {
		add_menu_page( 'Motion Studio', 'Motion Studio', MS_CAP, 'motion-studio', array( __CLASS__, 'render' ), 'dashicons-art', 61 );
	}

	private static function check( $action ) {
		if ( ! current_user_can( MS_CAP ) ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( $action );
	}

	/** Remember a one-time notice for this user (never taken from the URL, so it cannot be spoofed). */
	private static function back( $msg ) {
		set_transient( 'ms_notice_' . get_current_user_id(), (string) $msg, 60 );
		wp_safe_redirect( add_query_arg( 'ms_msg', '1', admin_url( 'admin.php?page=motion-studio' ) ) );
		exit;
	}

	private static function take_notice() {
		if ( empty( $_GET['ms_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return '';
		}
		$k   = 'ms_notice_' . get_current_user_id();
		$msg = get_transient( $k );
		delete_transient( $k );
		return is_string( $msg ) ? $msg : '';
	}

	public static function handle_settings() {
		self::check( 'ms_settings' );
		$old      = MS_Store::settings();
		$preset   = isset( $_POST['ai_preset'] ) ? sanitize_key( wp_unslash( $_POST['ai_preset'] ) ) : MS_Store::ai_preset();
		$preset   = in_array( $preset, array( 'gemini', 'openrouter', 'ollama', 'custom' ), true ) ? $preset : 'gemini';
		$provider = 'gemini' === $preset ? 'gemini' : 'openai';
		$key      = isset( $_POST['ai_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['ai_api_key'] ) ) ) : '';
		$clear    = ! empty( $_POST['ai_clear'] );
		$old_key  = 'gemini' === $provider ? (string) $old['gemini_key'] : (string) $old['compatible_key'];
		$key      = $clear ? '' : ( '' !== $key ? $key : $old_key );
		$key      = strlen( $key ) <= 500 && ! preg_match( '/[\r\n\x00-\x1F\x7F]/', $key ) ? $key : '';
		$model    = isset( $_POST['ai_model'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['ai_model'] ) ) ) : '';
		if ( '' === $model ) {
			$model = 'gemini' === $provider ? $old['gemini_model'] : $old['compatible_model'];
		}
		$model = preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:\/\-]{0,119}$/', $model ) ? $model : ( 'gemini' === $provider ? 'gemini-3.5-flash-lite' : 'llama3.2:3b' );
		$base  = isset( $_POST['ai_base_url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['ai_base_url'] ) ) ), array( 'http', 'https' ) ) : '';
		$parts = $base ? wp_parse_url( $base ) : false;
		if ( ! $parts || empty( $parts['host'] ) || ! in_array( isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '', array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			$base = 'http://127.0.0.1:11434/v1';
		}
		update_option(
			'ms_settings',
			array(
				'gemini_key'   => 'gemini' === $provider ? $key : (string) $old['gemini_key'],
				'gemini_model' => 'gemini' === $provider ? $model : $old['gemini_model'],
				'compatible_model' => 'openai' === $provider ? $model : $old['compatible_model'],
				'compatible_key' => 'openai' === $provider ? $key : (string) $old['compatible_key'],
				'ai_provider'  => $provider,
				'ai_preset'    => $preset,
				'ai_base_url'  => untrailingslashit( $base ),
				'reduced' => empty( $_POST['reduced'] ) ? 0 : 1,
				'mobile'  => empty( $_POST['mobile'] ) ? 0 : 1,
				'offset'  => isset( $_POST['offset'] ) ? max( 0, min( 0.9, (float) $_POST['offset'] ) ) : 0.15,
				'strict_html' => empty( $_POST['strict_html'] ) ? 0 : 1,
				'delete_data' => empty( $_POST['delete_data'] ) ? 0 : 1,
			)
		);
		self::back( 'Settings saved.' );
	}

	public static function handle_reset() {
		self::check( 'ms_reset' );
		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		if ( $key ) {
			MS_Store::reset( $key );
		}
		self::back( 'Reset done (a revision was kept, you can restore it).' );
	}

	public static function handle_restore() {
		self::check( 'ms_restore' );
		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$i   = isset( $_POST['rev'] ) ? absint( $_POST['rev'] ) : 0;
		self::back( MS_Store::restore( $key, $i ) ? 'Revision restored.' : 'Revision not found.' );
	}

	public static function handle_export() {
		self::check( 'ms_export' );
		$out = array(
			'plugin'   => 'motion-studio',
			'version'  => MS_VERSION,
			'settings' => array_diff_key( MS_Store::settings(), array( 'gemini_key' => 1, 'compatible_key' => 1 ) ), // never export secrets.
			'global'   => MS_Store::get_global(),
			'pages'    => array(),
		);
		$index = (array) get_option( 'ms_index', array() );
		foreach ( array_keys( $index ) as $key ) {
			$out['pages'][ $key ] = array(
				'meta' => $index[ $key ],
				'data' => MS_Store::get_page( $key ),
			);
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=motion-studio-' . gmdate( 'Y-m-d' ) . '.json' );
		echo wp_json_encode( $out, JSON_PRETTY_PRINT );
		exit;
	}

	public static function handle_import() {
		self::check( 'ms_import' );
		$f = isset( $_FILES['file'] ) ? $_FILES['file'] : array(); // phpcs:ignore
		if ( empty( $f['tmp_name'] ) || ! empty( $f['error'] ) || ! is_uploaded_file( $f['tmp_name'] ) ) {
			self::back( 'No file uploaded.' );
		}
		if ( ! empty( $f['size'] ) && $f['size'] > 5 * MB_IN_BYTES ) {
			self::back( 'That file is too large (limit 5 MB).' );
		}
		$json = json_decode( (string) file_get_contents( $f['tmp_name'] ), true ); // phpcs:ignore
		if ( ! is_array( $json ) || ( isset( $json['plugin'] ) ? $json['plugin'] : '' ) !== 'motion-studio' ) {
			self::back( 'That is not a Motion Studio export file.' );
		}
		if ( ! empty( $json['global'] ) ) {
			MS_Store::save_global( MS_Store::sanitize_data( $json['global'] ) );
		}
		$n = 0;
		foreach ( array_slice( (array) ( isset( $json['pages'] ) ? $json['pages'] : array() ), 0, 500, true ) as $key => $p ) {
			$key = sanitize_key( $key );
			if ( '' === $key || '_global' === $key || ! is_array( $p ) ) {
				continue;
			}
			$meta = isset( $p['meta'] ) && is_array( $p['meta'] ) ? $p['meta'] : array();
			MS_Store::save_page( $key, MS_Store::sanitize_data( isset( $p['data'] ) ? $p['data'] : array() ), $meta );
			$n++;
		}
		self::back( sprintf( 'Imported global design + %d page(s).', $n ) );
	}

	private static function form_open( $action ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
	}

	public static function render() {
		$s     = MS_Store::settings();
		$index = (array) get_option( 'ms_index', array() );
		$glob  = MS_Store::get_global();
		$pages = get_pages( array( 'number' => 200 ) );
		?>
		<div class="wrap">
			<h1 style="display:flex;align-items:center;gap:8px"><span class="dashicons dashicons-art"></span> Motion Studio</h1>
			<?php $notice = self::take_notice(); ?>
			<?php if ( '' !== $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>

			<div class="card" style="max-width:820px">
				<h2>Open the visual editor</h2>
				<p>Pick a page, click any element and edit content, animations, FX, text styles and layout. Tip: you can also use <strong>“Edit with Motion Studio”</strong> in the admin bar on any page.</p>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="<?php echo esc_attr( MS_Editor::SLUG ); ?>">
					<select name="url" style="min-width:320px">
						<option value="<?php echo esc_attr( home_url( '/' ) ); ?>">Home page</option>
						<?php foreach ( $pages as $p ) : ?>
							<option value="<?php echo esc_attr( get_permalink( $p ) ); ?>"><?php echo esc_html( $p->post_title ? $p->post_title : '#' . $p->ID ); ?></option>
						<?php endforeach; ?>
					</select>
					<button class="button button-primary button-hero" style="vertical-align:middle">Launch Editor</button>
				</form>
			</div>

			<?php MS_Site_Kits::render_card(); ?>

			<div class="card" style="max-width:820px">
				<h2>Edited pages</h2>
				<table class="widefat striped">
					<thead><tr><th>Page</th><th>Rules</th><th>Updated</th><th>Actions</th></tr></thead>
					<tbody>
					<tr>
						<td><strong>Global (all pages)</strong> – header, menu, footer…</td>
						<td><?php echo (int) count( $glob['rules'] ); ?></td>
						<td>—</td>
						<td><?php self::row_actions( '_global' ); ?></td>
					</tr>
					<?php foreach ( $index as $key => $row ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( $row['url'] ); ?>" target="_blank"><?php echo esc_html( $row['title'] ); ?></a></td>
							<td><?php echo (int) $row['rules']; ?></td>
							<td><?php echo esc_html( human_time_diff( $row['updated'] ) ); ?> ago</td>
							<td>
								<a class="button button-small" href="<?php echo esc_url( MS_Editor::editor_url( $row['url'] ) ); ?>">Edit</a>
								<?php self::row_actions( $key ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<div class="card" style="max-width:820px">
				<h2>Settings</h2>
				<?php self::form_open( 'ms_settings' ); ?>
					<p><label><input type="checkbox" name="reduced" value="1" <?php checked( $s['reduced'] ); ?>> Respect visitors’ “reduce motion” system setting (recommended for accessibility)</label></p>
					<p><label><input type="checkbox" name="mobile" value="1" <?php checked( $s['mobile'] ); ?>> Run animations &amp; FX on phones</label></p>
					<p><label>Default scroll trigger point <input type="number" step="0.05" min="0" max="0.9" name="offset" value="<?php echo esc_attr( $s['offset'] ); ?>" style="width:80px"></label> <span class="description">(0 = as soon as visible, 0.5 = half visible)</span></p>
					<h3>AI assistant</h3>
					<p><label>AI service <select name="ai_preset" id="ms-ai-provider">
						<option value="gemini" <?php selected( MS_Store::ai_preset(), 'gemini' ); ?>>Google Gemini API (free tier)</option>
						<option value="openrouter" <?php selected( MS_Store::ai_preset(), 'openrouter' ); ?>>OpenRouter (free model router)</option>
						<option value="ollama" <?php selected( MS_Store::ai_preset(), 'ollama' ); ?>>Ollama (run models on my computer)</option>
						<option value="custom" <?php selected( MS_Store::ai_preset(), 'custom' ); ?>>Custom OpenAI-compatible API</option>
					</select></label></p>
					<p id="ms-ai-base-row"><label>API base URL <input type="url" name="ai_base_url" value="<?php echo esc_attr( $s['ai_base_url'] ); ?>" data-base-openrouter="https://openrouter.ai/api/v1" data-base-ollama="http://127.0.0.1:11434/v1" style="min-width:320px" placeholder="http://127.0.0.1:11434/v1"></label><br><span class="description">Filled automatically for OpenRouter and Ollama. For custom services, enter their OpenAI-compatible API URL.</span></p>
					<p><label>Model <input type="text" id="ms-ai-model" name="ai_model" value="<?php echo esc_attr( MS_Store::ai_model() ); ?>" data-model-gemini="<?php echo esc_attr( $s['gemini_model'] ); ?>" data-model-openrouter="openrouter/free" data-model-ollama="llama3.2:3b" data-model-custom="<?php echo esc_attr( $s['compatible_model'] ); ?>" style="width:260px"></label> <span class="description">The free OpenRouter router chooses an eligible free text model each request. You can also enter a specific model ID supported by your selected service.</span></p>
					<p><label>API key <input type="password" name="ai_api_key" value="" autocomplete="new-password" style="min-width:320px" placeholder="<?php echo MS_Store::ai_key() ? esc_attr( '•••••••• (saved – leave empty to keep)' ) : ( 'gemini' === MS_Store::ai_provider() ? 'Paste your Gemini API key' : ( 'ollama' === MS_Store::ai_preset() ? 'Not required for local Ollama' : 'Paste your provider API key' ) ); ?>" data-placeholder-gemini="<?php echo ( ( defined( 'MS_AI_API_KEY' ) && MS_AI_API_KEY ) || MS_Store::gemini_key() ) ? esc_attr( '•••••••• (saved – leave empty to keep)' ) : esc_attr( 'Paste your Gemini API key' ); ?>" data-placeholder-openrouter="<?php echo ( ( defined( 'MS_AI_API_KEY' ) && MS_AI_API_KEY ) || ! empty( $s['compatible_key'] ) ) ? esc_attr( '•••••••• (saved – leave empty to keep)' ) : esc_attr( 'Paste your OpenRouter API key' ); ?>" data-placeholder-ollama="<?php echo ( defined( 'MS_AI_API_KEY' ) || ! empty( $s['compatible_key'] ) ) ? esc_attr( '•••••••• (saved – leave empty to keep)' ) : esc_attr( 'Not required for local Ollama' ); ?>" data-placeholder-custom="<?php echo ( ( defined( 'MS_AI_API_KEY' ) && MS_AI_API_KEY ) || ! empty( $s['compatible_key'] ) ) ? esc_attr( '•••••••• (saved – leave empty to keep)' ) : esc_attr( 'Paste your provider API key if required' ); ?>"></label></p>
					<p><label><input type="checkbox" name="ai_clear" value="1"> Remove the saved API key</label></p>
					<p class="description">The key stays on your server. Gemini and OpenRouter require an account and API key; their free quotas and models can change. OpenRouter’s free router is limited and may be busy. Ollama is free to run locally without a key: install it on the same machine as WordPress and download the model you want. AI prompts, selected text, and editor context are sent to the chosen provider when you use AI.</p>
					<?php if ( defined( 'MS_AI_API_KEY' ) || ( 'gemini' === MS_Store::ai_provider() && defined( 'MS_GEMINI_KEY' ) ) ) : ?><p class="description">An API key constant is defined in wp-config.php and takes precedence over the saved key.</p><?php endif; ?>
					<script>(function(){var p=document.getElementById('ms-ai-provider'),m=document.getElementById('ms-ai-model'),k=document.querySelector('input[name="ai_api_key"]'),u=document.querySelector('input[name="ai_base_url"]'),r=document.getElementById('ms-ai-base-row');if(!p||!m)return;p.addEventListener('change',function(){var v=p.value;m.value=m.getAttribute('data-model-'+v)||'';if(k)k.placeholder=k.getAttribute('data-placeholder-'+v)||'';if(u&&v!=='gemini'){var b=u.getAttribute('data-base-'+v);if(b)u.value=b;}if(r)r.style.display=v==='gemini'?'none':'';});if(r&&p.value==='gemini')r.style.display='none';})();</script>
					<h3>Security</h3>
					<p><label><input type="checkbox" name="strict_html" value="1" <?php checked( $s['strict_html'] ); ?>> Always filter HTML saved from the editor (even for administrators who can post unfiltered HTML) – recommended</label></p>
					<p><label><input type="checkbox" name="delete_data" value="1" <?php checked( $s['delete_data'] ); ?>> Delete all Motion Studio data when the plugin is deleted</label></p>
					<p><button class="button button-primary">Save settings</button></p>
				</form>
			</div>

			<div class="card" style="max-width:820px">
				<h2>Import / Export</h2>
				<p>Move your whole design (global + all pages) to another site.</p>
				<?php self::form_open( 'ms_export' ); ?><button class="button">Download export (.json)</button></form>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:10px">
					<input type="hidden" name="action" value="ms_import"><?php wp_nonce_field( 'ms_import' ); ?>
					<input type="file" name="file" accept=".json,application/json" required>
					<button class="button">Import</button>
				</form>
			</div>
		</div>
		<?php
	}

	private static function row_actions( $key ) {
		$revs = MS_Store::revisions( $key );
		self::form_open( 'ms_reset' );
		echo '<input type="hidden" name="key" value="' . esc_attr( $key ) . '"><button class="button button-small" onclick="return confirm(\'Reset all Motion Studio edits here?\')">Reset</button></form> ';
		if ( $revs ) {
			self::form_open( 'ms_restore' );
			echo '<input type="hidden" name="key" value="' . esc_attr( $key ) . '"><select name="rev">';
			foreach ( $revs as $i => $r ) {
				echo '<option value="' . (int) $i . '">' . esc_html( human_time_diff( $r['time'] ) ) . ' ago (' . (int) count( $r['data']['rules'] ) . ' rules)</option>';
			}
			echo '</select> <button class="button button-small">Restore</button></form>';
		}
	}
}
