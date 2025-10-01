<?php

namespace WashWindowApp;

use GuzzleHttp\Client;
use WashWindowApp\JobberService;

class WakeUp {
    public function __construct() {
        add_action('admin_menu', [$this, 'addSettingsPage']);
        add_action('admin_init', [$this, 'registerSettings']);
        add_action('admin_notices', [$this, 'showNotices']);
        add_action('rest_api_init', [$this, 'registerJobberCallback']);
        add_action('wp_enqueue_scripts', [$this, 'enqueueAssets']);
        add_shortcode('jobber_form', [$this, 'renderShortcode']);
        add_action('wp_ajax_jobber_create_job', [$this, 'handleAjax']);
        add_action('wp_ajax_nopriv_jobber_create_job', [$this, 'handleAjax']);
    }

    public function addSettingsPage() {
        add_options_page('Jobber API Settings', 'Jobber Settings', 'manage_options', 'jobber-settings', [$this, 'renderSettingsPage']);
    }

    public function registerSettings() {
        register_setting('jobber_settings_group', 'jobber_client_id');
        register_setting('jobber_settings_group', 'jobber_client_secret');
        register_setting('jobber_settings_group', 'jobber_access_token');
    }

    public function renderSettingsPage() {
        $clientId = get_option('jobber_client_id');
        $redirectUri = 'https://www.officecleanservice.com/wp-json/jobber/v1/callback';
        $authUrl = "https://api.getjobber.com/api/oauth/authorize?response_type=code&client_id={$clientId}&redirect_uri={$redirectUri}&scope=read_clients write_clients";

?>
        <div class="wrap">
            <h1>Jobber API Settings</h1>
            <?php if (get_option('jobber_api_connected')): ?>
                <div class="notice notice-success">
                    <p><strong>✅ Connected to Jobber API</strong></p>
                </div>
            <?php endif; ?>
            <form method="post" action="options.php">
                <?php settings_fields('jobber_settings_group'); ?>
                <?php do_settings_sections('jobber_settings_group'); ?>
                <table class="form-table">
                    <tr>
                        <th>Client ID</th>
                        <td><input type="text" name="jobber_client_id" value="<?php echo esc_attr($clientId); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>Client Secret</th>
                        <td><input type="text" name="jobber_client_secret" value="<?php echo esc_attr(get_option('jobber_client_secret')); ?>" class="regular-text" /></td>
                    </tr>
                </table>
                <?php submit_button('Save Settings'); ?>
            </form>
            <?php if ($clientId): ?>
                <hr>
                <h2>Connect to Jobber</h2>
                <p><a href="<?php echo esc_url($authUrl); ?>" class="button button-primary">Authorize with Jobber</a></p>
            <?php endif; ?>
        </div>
<?php
    }

    public function registerJobberCallback() {
        register_rest_route('jobber/v1', '/callback', [
            'methods' => 'GET',
            'callback' => [$this, 'handleJobberCallback'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function handleJobberCallback($request) {
        $code = $request->get_param('code');
        if (!$code) {
            set_transient('jobber_auth_error', 'Authorization code missing.', 30);
            return new \WP_Error('missing_code', 'Authorization code missing', ['status' => 400]);
        }

        $clientId = get_option('jobber_client_id');
        $clientSecret = get_option('jobber_client_secret');
        $redirectUri = 'https://www.officecleanservice.com/wp-json/jobber/v1/callback';

        try {
            $client = new Client();
            $response = $client->post('https://api.getjobber.com/api/oauth/token', [
                'form_params' => [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'code' => $code,
                    'grant_type' => 'authorization_code',
                    'redirect_uri' => $redirectUri,
                ],
                'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            ]);

            $body = json_decode($response->getBody(), true);
            if (isset($body['access_token'])) {
                update_option('jobber_access_token', $body['access_token']);
                update_option('jobber_api_connected', true);
                set_transient('jobber_auth_success', 'Successfully connected to Jobber!', 30);
                wp_redirect(admin_url('options-general.php?page=jobber-settings'));
                exit;
            } else {
                set_transient('jobber_auth_error', 'Unexpected response from Jobber.', 30);
                wp_redirect(admin_url('options-general.php?page=jobber-settings'));
                exit;
            }
        } catch (\Exception $e) {
            set_transient('jobber_auth_error', 'Connection failed: ' . $e->getMessage(), 30);
            return new \WP_Error('request_failed', $e->getMessage(), ['status' => 500]);
        }
    }

    public function showNotices() {
        if ($msg = get_transient('jobber_auth_success')) {
            echo "<div class='notice notice-success is-dismissible'><p>{$msg}</p></div>";
            delete_transient('jobber_auth_success');
        }
        if ($msg = get_transient('jobber_auth_error')) {
            echo "<div class='notice notice-error is-dismissible'><p>{$msg}</p></div>";
            delete_transient('jobber_auth_error');
        }
    }

    public function enqueueAssets() {
        wp_enqueue_script('jobber-service-app', plugin_dir_url(__DIR__) . '../src/js/index.js', [], null, true);
        wp_enqueue_style('jobber-service-style', plugin_dir_url(__DIR__) . '../src/js/react-window-washing-app.css');
    }

    public function renderShortcode() {
        return '<div id="jobber-form-root"></div>';
    }

    public function handleAjax() {
        try {
            $payload = json_decode(file_get_contents('php://input'), true);
            $data = $payload['data'] ?? [];

            error_log('Jobber AJAX received: ' . print_r($payload, true));

            if (empty($data['email']) || empty($data['firstName']) || empty($data['lastName']) || empty($data['phone']) || empty($data['companyName'])) {
                wp_send_json_error(['message' => 'Missing required fields']);
            }

            $jobber = new JobberService();
            $result = $jobber->handleSubmission($data);

            if (isset($result['error'])) {
                wp_send_json_error(['message' => $result['error'], 'rawResponse' => $result['rawResponse'] ?? null]);
            }

            wp_send_json_success([
                'message' => 'Client created successfully',
                'client' => [
                    'id' => $result['clientId'],
                    'firstName' => $result['firstName'],
                    'lastName' => $result['lastName']
                ],
                'rawResponse' => $result ?? null
            ]);
        } catch (\Throwable $e) {
            error_log('Jobber AJAX fatal error: ' . $e->getMessage());
            wp_send_json_error(['message' => 'Server error: ' . $e->getMessage()]);
        }
    }
}
