<?php
/**
 * Logs class
 *
 */

use CSLFW\Includes\CSLFW_Helpers;

if ( ! defined( 'ABSPATH' ) ) exit;

if ( class_exists( 'CSLFW_Logs', false ) ) {
    return new CSLFW_Logs();
}

if( !class_exists('CSLFW_Logs') ) {
    class CSLFW_Logs
    {
        /**
         * Bump to re-run the directory guards on sites that already ran them.
         */
        const LOG_GUARD_VERSION = '1';

        /**
         * @var CSLFW_Helpers
         */
        private $helpers;
        private $upload;
        /**
         * @var mixed
         */
        private $upload_dir;
        /**
         * @var string
         */
        private $logs_dir;
        /**
         * @var array|false
         */
        private $files;
        /**
         * @var array
         */
        private $result;
        /**
         * @var array
         */
        private $handles;
        /**
         * @var string
         */
        private $viewed_log;

        function __construct()
        {
            $this->helpers = new CSLFW_Helpers();
            $this->upload     = wp_upload_dir();
            $this->upload_dir = $this->upload['basedir'];
            $this->logs_dir   = $this->upload_dir . '/cargo-shipping-location';
            $this->files      = @scandir( $this->logs_dir ); // @codingStandardsIgnoreLine.

            $this->result      = [];
            $this->handles     = [];
            $this->viewed_log  = '';
        }

        public function get_wp_filesystem()
        {
            global $wp_filesystem;

            if ( ! function_exists('WP_Filesystem') ) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }

            return WP_Filesystem();
        }

        public function add_menu_link() {
            add_submenu_page('loaction_api_settings', 'Log Files', 'Log Files', 'manage_options', 'cargo_shipping_log', [$this, 'logs']);
        }

        public function logs(){
            $this->helpers->check_woo();
            $this->helpers->load_template('logs');
        }

        /**
         * Write the web-server guards that keep the log directory private.
         *
         * The logs live under wp-content/uploads, which the web server hands
         * out directly, and the filename used to be nothing but a date. That
         * made order_log_<today>.txt fetchable by anyone who could guess the
         * date, exposing customer names, phones, emails and street addresses.
         *
         * Called on every write rather than only at directory creation, so
         * installs upgrading from 6.0 and earlier get protected as well, not
         * just fresh ones. Both files are written only when missing, so the
         * cost after the first call is two stat() calls.
         *
         * Note this only covers Apache. A host running nginx on its own
         * ignores .htaccess entirely, which is why the filename also carries
         * a random suffix. See get_log_suffix().
         *
         * @param string $dir Absolute path to the log directory.
         * @return void
         */
        protected function protect_log_dir( $dir ) {
            global $wp_filesystem;

            $htaccess = $dir . '/.htaccess';
            if ( ! $wp_filesystem->exists( $htaccess ) ) {
                $rules = "# Cargo Shipping Location: these logs contain personal data.\n"
                       . "# Deny all direct web access.\n"
                       . "<IfModule mod_authz_core.c>\n"
                       . "    Require all denied\n"
                       . "</IfModule>\n"
                       . "<IfModule !mod_authz_core.c>\n"
                       . "    Order allow,deny\n"
                       . "    Deny from all\n"
                       . "</IfModule>\n";
                $wp_filesystem->put_contents( $htaccess, $rules, FS_CHMOD_FILE );
            }

            // Stops directory listing on servers that have indexes enabled.
            $index = $dir . '/index.html';
            if ( ! $wp_filesystem->exists( $index ) ) {
                $wp_filesystem->put_contents( $index, '', FS_CHMOD_FILE );
            }
        }

        /**
         * Ensure the guards exist even on sites that never write another log.
         *
         * protect_log_dir() runs on write, which covers stores that are still
         * creating shipments. A store that has gone quiet would otherwise keep
         * serving its existing logs indefinitely, since nothing would ever
         * trigger the write path again. Run the guards once per site from
         * wp-admin to close that gap.
         *
         * Keyed on a version constant so that a later change to the rules can
         * be rolled out by bumping it.
         *
         * @return void
         */
        public function ensure_log_dir_protected() {
            global $wp_filesystem;

            if ( get_option( 'cslfw_log_guard' ) === self::LOG_GUARD_VERSION ) {
                return;
            }

            $this->get_wp_filesystem();

            if ( ! $wp_filesystem || ! $wp_filesystem->is_dir( $this->logs_dir ) ) {
                return;
            }

            $this->protect_log_dir( $this->logs_dir );
            $this->migrate_legacy_logs();

            update_option( 'cslfw_log_guard', self::LOG_GUARD_VERSION, false );
        }

        /**
         * Rename pre-6.0.1 logs so their paths stop being guessable.
         *
         * Logs written before this release were named order_log_<date>.txt,
         * so anyone could fetch one by guessing the date. A deny rule does not
         * rescue them: plenty of hosts ignore .htaccess altogether and serve
         * .txt straight through, so renaming is the only mitigation that holds
         * regardless of server configuration.
         *
         * Deliberately non-destructive. Nothing is deleted and no content is
         * read or rewritten, so the merchant keeps their history and the files
         * stay listed, viewable and deletable in the admin log viewer.
         *
         * @return int Number of files renamed.
         */
        protected function migrate_legacy_logs() {
            global $wp_filesystem;

            // Eight digits then .txt, so files already carrying a suffix are
            // left alone and the migration is safe to run more than once.
            $legacy = glob( $this->logs_dir . '/order_log_[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9].txt' );

            if ( empty( $legacy ) ) {
                return 0;
            }

            $suffix  = $this->get_log_suffix();
            $renamed = 0;

            foreach ( $legacy as $path ) {
                $date   = substr( basename( $path ), strlen( 'order_log_' ), 8 );
                $target = sprintf( '%s/order_log_%s-%s.txt', $this->logs_dir, $date, $suffix );

                // Never clobber today's live log, or an earlier migration.
                $attempt = 2;
                while ( $wp_filesystem->exists( $target ) ) {
                    $target = sprintf( '%s/order_log_%s-%s-%d.txt', $this->logs_dir, $date, $suffix, $attempt );
                    $attempt++;
                }

                if ( $wp_filesystem->move( $path, $target, false ) ) {
                    $renamed++;
                }
            }

            return $renamed;
        }

        /**
         * Per-install random suffix for log filenames.
         *
         * A date alone is guessable, which leaves the deny rule as the only
         * thing between the log and the public. With a suffix, a host that
         * ignores .htaccess still will not serve the file to someone who has
         * not already been told the name.
         *
         * Generated once and stored, so the admin log viewer keeps finding
         * earlier days' files instead of orphaning a new file every request.
         *
         * @return string Alphanumeric, safe to put in a filename.
         */
        protected function get_log_suffix() {
            $suffix = get_option( 'cslfw_log_suffix' );

            if ( ! $suffix ) {
                $suffix = wp_generate_password( 16, false, false );
                add_option( 'cslfw_log_suffix', $suffix, '', false );
            }

            return $suffix;
        }

        /**
         * @param $msg
         *
         * Add Log for Order
         */
        function add_log_message($msg, $data = []) {
            global $wp_filesystem;

            if ( ! function_exists('WP_Filesystem') ) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }

            // Initialize filesystem
            WP_Filesystem();

            $upload     = wp_upload_dir();
            $upload_dir = $upload['basedir'] . '/cargo-shipping-location';

            // Create directory if not exists
            if ( ! $wp_filesystem->is_dir($upload_dir) ) {
                $wp_filesystem->mkdir($upload_dir, FS_CHMOD_DIR);
            }

            // Keep the directory out of reach of the web server.
            $this->protect_log_dir($upload_dir);

            $path = $upload_dir . '/order_log_' . gmdate('Ymd') . '-' . $this->get_log_suffix() . '.txt';

            // Build message
            $timestamp = '[' . gmdate('Y-m-d H:i:s') . '] ';
            $msg       = $timestamp . $msg;
            $message   = empty($data)
                ? $msg . PHP_EOL
                : $msg . ' ' . wc_print_r($data, true) . PHP_EOL;

            // Append or create file
            if ( $wp_filesystem->exists($path) ) {
                // Read existing content and append
                $existing = $wp_filesystem->get_contents($path);
                $wp_filesystem->put_contents(
                    $path,
                    $existing . $message,
                    FS_CHMOD_FILE
                );
            } else {
                // Create new file
                $wp_filesystem->put_contents(
                    $path,
                    $message,
                    FS_CHMOD_FILE
                );
            }
        }

        /**
         * @param $msg
         */
        function add_debug_message($msg, $data = []) {
            if (get_option('cslfw_debug_mode')) {
                $this->add_log_message($msg, $data);
            }
        }

        public function get_logs() {
            if ( ! empty( $this->files ) ) {
                foreach ( $this->files as $key => $value ) {
                    if ( ! in_array( $value, ['.', '..'], true ) ) {
                        if ( ! is_dir( $value ) && strstr( $value, '.txt' ) ) {
                            $this->result[ sanitize_title( $value ) ] = $value;
                        }
                    }
                }
            }
            $this->result = array_reverse($this->result);

            if ( ! empty( $_REQUEST['log_file'] ) && isset( $this->result[ sanitize_title( wp_unslash( $_REQUEST['log_file'] ) ) ] ) ){
                $this->viewed_log = $this->result[ sanitize_title( wp_unslash( $_REQUEST['log_file'] ) ) ];
            } elseif ( ! empty( $this->result ) ) {
                $this->viewed_log = current( $this->result );
            }

            $handle = ! empty( $this->viewed_log ) ? $this->get_log_file_handle_op( $this->viewed_log ) : '';

            if ( ! empty( $_REQUEST['handle'] ) ) { // WPCS: input var ok, CSRF ok.
                $this->remove_log_op();
            }


            $logs = [
                'current_view'  => $this->viewed_log,
                'files'         => $this->result,
                'logs_dir'      => $this->logs_dir,
            ];
            return (object) $logs;
        }

        function get_log_file_handle_op( $filename ) {
            return substr( $filename, 0, strlen( $filename ) > 48 ? strlen( $filename ) - 48 : strlen( $filename ) - 4 );
        }

        function remove_log_op() {
            if ( empty( $_REQUEST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field(wp_unslash( $_REQUEST['_wpnonce'] ) ), 'remove_log' ) ) { // WPCS: input var ok, sanitization ok.
                wp_die( esc_html__( 'Action failed. Please refresh the page and retry.', 'cargo-shipping-location-for-woocommerce' ) );
            }

            if ( ! empty( $_REQUEST['handle'] ) ) {
                $this->remove_op( sanitize_title(wp_unslash( $_REQUEST['handle'] ) ) );
            }

            wp_safe_redirect( esc_url_raw( admin_url( 'admin.php?page=cargo_shipping_log' ) ) );
            exit();
        }

        function remove_op($handle) {
            global $wp_filesystem;

            if ( ! function_exists('WP_Filesystem') ) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }

            WP_Filesystem();

            $removed    = false;
            $result_new = [];

            if ( ! empty( $this->files ) ) {
                foreach ( $this->files as $kye => $value ) {
                    if ( ! in_array( $value, ['.', '..'], true ) ) {
                        if ( ! is_dir( $value ) && strstr( $value, '.txt' ) ) {
                            $result_new[ sanitize_title( $value ) ] = $value;
                        }
                    }
                }
            }

            $handle = sanitize_title( $handle );

            if ( isset( $result_new[ $handle ] ) && $result_new[ $handle ] ) {
                $base_dir = realpath( trailingslashit( $this->logs_dir ) );
                $file     = realpath( trailingslashit( $this->logs_dir ) . $result_new[ $handle ] );

                // Security check: ensure file is inside logs dir
                if ( $file && 0 === stripos( $file, $base_dir ) && $wp_filesystem->is_file( $file ) ) {

                    $this->close_op( $file );

                    // WP way instead of is_writable() + unlink()
                    if ( $wp_filesystem->exists( $file ) ) {
                        $removed = $wp_filesystem->delete( $file );
                    }
                }
            }

            return $removed;
        }

        public function close_op( $handle ) {
            $this->result = false;

            if ( $this->is_open_op( $handle ) ) {
                $this->result = fclose( $this->handles[ $handle ] ); // @codingStandardsIgnoreLine.
                unset( $this->handles[ $handle ] );
            }
            return $this->result;
        }

        function is_open_op($handle) {
            return array_key_exists( $handle, $this->handles ) && is_resource( $this->handles[ $handle ] );
        }
    }
}
