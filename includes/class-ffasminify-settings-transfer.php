<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FFASMINIFY_Settings_Transfer {
	const PLUGIN = 'ffas-minify-assets';
	const OPTION = 'ffasminify_minify_settings';

	public static function hooks() {
		add_action( 'admin_post_ffasminify_export_settings', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_ffasminify_import_settings', array( __CLASS__, 'import' ) );
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Export / Import Settings', 'ffas-minify-assets' ); ?></h1>
			<p><?php esc_html_e( 'Download minify settings as JSON or import a JSON file previously exported by FFAS Minify Assets.', 'ffas-minify-assets' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'ffasminify_export' ); ?>
				<input type="hidden" name="action" value="ffasminify_export_settings" />
				<?php submit_button( __( 'Download settings', 'ffas-minify-assets' ) ); ?>
			</form>
			<hr />
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'ffasminify_import' ); ?>
				<input type="hidden" name="action" value="ffasminify_import_settings" />
				<input type="file" name="settings_file" accept=".json,application/json" required />
				<?php submit_button( __( 'Import settings', 'ffas-minify-assets' ), 'secondary' ); ?>
			</form>
		</div>
		<?php
	}

	public static function export() {
		self::authorize( 'ffasminify_export' );

		$payload = array(
			'plugin'   => self::PLUGIN,
			'settings' => array(
				self::OPTION => FFASMINIFY_Minify_Tools::sanitize_settings( get_option( self::OPTION, array() ) ),
			),
		);

		nocache_headers();
		header( 'Content-Type: application/json; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename=ffas-minify-assets-settings.json' );
		echo wp_json_encode( $payload, JSON_PRETTY_PRINT );
		exit;
	}

	public static function import() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'ffas-minify-assets' ) );
		}
		check_admin_referer( 'ffasminify_import' );

		$error = isset( $_FILES['settings_file']['error'] ) ? absint( $_FILES['settings_file']['error'] ) : UPLOAD_ERR_NO_FILE;
		$size  = isset( $_FILES['settings_file']['size'] ) ? absint( $_FILES['settings_file']['size'] ) : 0;
		$name  = isset( $_FILES['settings_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['settings_file']['name'] ) ) : '';
		$tmp   = isset( $_FILES['settings_file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['settings_file']['tmp_name'] ) ) : '';

		if ( UPLOAD_ERR_OK !== $error || ! $tmp || ! is_uploaded_file( $tmp ) ) {
			wp_die( esc_html__( 'The settings file upload is invalid.', 'ffas-minify-assets' ) );
		}
		if ( $size < 1 || $size > 1048576 || 'json' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			wp_die( esc_html__( 'Choose a JSON settings file no larger than 1 MB.', 'ffas-minify-assets' ) );
		}

		// The file is a verified PHP upload and is read once without moving it into a public directory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$json = file_get_contents( $tmp );
		$data = json_decode( (string) $json, true );

		if (
			! is_array( $data ) ||
			self::PLUGIN !== ( $data['plugin'] ?? '' ) ||
			! isset( $data['settings'][ self::OPTION ] ) ||
			! is_array( $data['settings'][ self::OPTION ] )
		) {
			wp_die( esc_html__( 'This is not a valid FFAS Minify Assets settings file.', 'ffas-minify-assets' ) );
		}

		update_option( self::OPTION, FFASMINIFY_Minify_Tools::sanitize_settings( $data['settings'][ self::OPTION ] ) );
		wp_safe_redirect( admin_url( 'admin.php?page=ffasminify-settings-transfer&imported=1' ) );
		exit;
	}

	private static function authorize( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'ffas-minify-assets' ) );
		}
		check_admin_referer( $action );
	}
}
