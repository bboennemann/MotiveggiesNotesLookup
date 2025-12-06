<?php
/**
 * Plugin Name: CSV-AI Lookup
 * Description: Page-scoped AI note lookup using CSV context and OpenAI structured output.
 * Version: 0.1.0
 * Author: Motiveggies
 */

if (!defined('ABSPATH')) {
    exit;
}

class CSV_AI_Lookup {
    /**
     * Singleton instance.
     *
     * @var self|null
     */
    private static $instance = null;
    private static $manual_rendered = false;
    private $access_denied = false;

    const OPTION_KEY = 'csv_ai_lookup_settings';
    const NONCE_ACTION = 'csv_ai_lookup_nonce';

    public function __construct() {
        self::$instance = $this;
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_filter('the_content', [$this, 'inject_form']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('wp_ajax_csv_ai_lookup', [$this, 'handle_ajax']);
        add_action('wp_ajax_nopriv_csv_ai_lookup', [$this, 'handle_ajax']);
        add_action('init', function () {
            add_shortcode('csv_ai_lookup', [$this, 'shortcode']);
        });
        add_action('widgets_init', [$this, 'register_widget']);
        add_action('elementor/widgets/register', [$this, 'register_elementor_widget']);
        add_action('init', [$this, 'register_block']);
        add_action('template_redirect', [$this, 'enforce_access_control'], 5);
    }

    public static function instance(): self {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function activate(): void {
        $instance = new self();
        $options = $instance->get_options();
        update_option(self::OPTION_KEY, $options);
    }

    public function get_default_options(): array {
        return [
            'api_key' => '',
            'model' => 'gpt-4o-mini',
            'temperature' => 1.0,
            'searching_text' => 'We are carefully picking the right Psychologist approved note for your childs important moment!',
            'require_login' => 1,
            'require_purchase' => 1,
            'purchase_required_message' => "Our psychologist-approved notes are available to customers who have bought our veggies.\nPlease make a purchase to access these resources.",
            'entries' => [],
        ];
    }

    public function get_options(): array {
        $saved = get_option(self::OPTION_KEY, []);
        $defaults = $this->get_default_options();
        $options = array_merge($defaults, $saved);

        if (!isset($options['entries']) || !is_array($options['entries'])) {
            $options['entries'] = [];
        }

        $sanitized_entries = [];
        foreach ($options['entries'] as $key => $entry) {
            $sanitized = $this->sanitize_entry($entry, $key);
            if (!$this->is_entry_empty($sanitized)) {
                $sanitized_entries[] = $sanitized;
            }
        }
        $options['entries'] = $sanitized_entries;

        $options['model'] = isset($options['model']) ? sanitize_text_field($options['model']) : $defaults['model'];
        $options['temperature'] = isset($options['temperature']) ? $this->sanitize_temperature($options['temperature']) : $defaults['temperature'];
        $options['api_key'] = isset($options['api_key']) ? sanitize_text_field($options['api_key']) : '';
        $options['searching_text'] = isset($options['searching_text'])
            ? sanitize_text_field($options['searching_text'])
            : $defaults['searching_text'];
        $options['purchase_required_message'] = isset($options['purchase_required_message'])
            ? sanitize_textarea_field($options['purchase_required_message'])
            : $defaults['purchase_required_message'];
        $options['require_login'] = isset($options['require_login']) ? (int) (bool) $options['require_login'] : $defaults['require_login'];
        $options['require_purchase'] = isset($options['require_purchase']) ? (int) (bool) $options['require_purchase'] : $defaults['require_purchase'];

        return $options;
    }

    public function register_menu(): void {
        add_menu_page(
            __('CSV-AI Lookup', 'csv-ai-lookup'),
            __('CSV-AI Lookup', 'csv-ai-lookup'),
            'manage_options',
            'csv-ai-lookup',
            [$this, 'render_settings_page'],
            'dashicons-analytics',
            81
        );
    }

    public function register_settings(): void {
        register_setting('csv_ai_lookup_options', self::OPTION_KEY, [
            'sanitize_callback' => [$this, 'sanitize_settings'],
        ]);
    }

    public function sanitize_settings(array $input): array {
        $options = $this->get_options();

        $options['api_key'] = isset($input['api_key']) ? sanitize_text_field($input['api_key']) : '';
        $options['model'] = isset($input['model']) ? sanitize_text_field($input['model']) : 'gpt-4o-mini';
        $options['temperature'] = isset($input['temperature']) ? $this->sanitize_temperature($input['temperature']) : 1.0;
        $options['searching_text'] = isset($input['searching_text'])
            ? sanitize_text_field($input['searching_text'])
            : $options['searching_text'];
        $options['purchase_required_message'] = isset($input['purchase_required_message'])
            ? sanitize_textarea_field($input['purchase_required_message'])
            : $options['purchase_required_message'];
        $options['require_login'] = !empty($input['require_login']) ? 1 : 0;
        $options['require_purchase'] = !empty($input['require_purchase']) ? 1 : 0;

        $entries = [];
        $existing_entries = isset($options['entries']) && is_array($options['entries']) ? $options['entries'] : [];
        $existing_by_id = [];
        foreach ($existing_entries as $existing_entry) {
            if (!empty($existing_entry['id'])) {
                $existing_by_id[$existing_entry['id']] = $existing_entry;
            }
        }
        $raw_entries = isset($input['entries']) && is_array($input['entries']) ? $input['entries'] : [];
        foreach ($raw_entries as $key => $entry) {
            $existing = [];
            if (is_string($key) && isset($existing_by_id[$key])) {
                $existing = $existing_by_id[$key];
            } elseif (isset($entry['id']) && isset($existing_by_id[$entry['id']])) {
                $existing = $existing_by_id[$entry['id']];
            }

            $sanitized = $this->sanitize_entry($entry, $key, $existing);
            if (!$this->is_entry_empty($sanitized)) {
                $entries[] = $sanitized;
            }
        }
        $options['entries'] = $entries;

        $options = $this->handle_file_uploads($options);

        add_settings_error('csv_ai_lookup_messages', 'settings_saved', __('Settings saved.', 'csv-ai-lookup'), 'updated');
        return $options;
    }

    private function handle_file_uploads(array $options): array {
        if (empty($_FILES['csv_ai_lookup_files'])) {
            return $options;
        }

        $files = $_FILES['csv_ai_lookup_files'];
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $indexById = [];
        foreach ($options['entries'] as $idx => $entry) {
            if (!empty($entry['id'])) {
                $indexById[$entry['id']] = $idx;
            }
        }

        foreach ($files['name'] as $key => $name) {
            if (empty($name)) {
                continue;
            }

            if (!isset($indexById[$key])) {
                continue;
            }

            if ($files['error'][$key] !== UPLOAD_ERR_OK) {
                add_settings_error('csv_ai_lookup_messages', 'upload_error_' . $key, sprintf(__('Error uploading CSV for entry %s.', 'csv-ai-lookup'), esc_html($key)));
                continue;
            }

            $file_array = [
                'name' => $files['name'][$key],
                'type' => $files['type'][$key],
                'tmp_name' => $files['tmp_name'][$key],
                'error' => $files['error'][$key],
                'size' => $files['size'][$key],
            ];

            $upload = wp_handle_upload($file_array, [
                'test_form' => false,
                'mimes' => [
                    'csv' => 'text/csv',
                    'txt' => 'text/plain',
                ],
            ]);

            if (isset($upload['error'])) {
                add_settings_error('csv_ai_lookup_messages', 'upload_error_' . $key, $upload['error']);
                continue;
            }

            $this->normalize_csv_encoding($upload['file']);

            $filetype = wp_check_filetype(basename($upload['file']), null);
            $attachment = [
                'post_mime_type' => $filetype['type'],
                'post_title' => sanitize_file_name(basename($upload['file'])),
                'post_content' => '',
                'post_status' => 'inherit',
            ];

            $attach_id = wp_insert_attachment($attachment, $upload['file']);
            if (is_wp_error($attach_id)) {
                add_settings_error('csv_ai_lookup_messages', 'upload_error_' . $key, $attach_id->get_error_message());
                continue;
            }

            $attach_data = wp_generate_attachment_metadata($attach_id, $upload['file']);
            wp_update_attachment_metadata($attach_id, $attach_data);
            $options['entries'][$indexById[$key]]['csv_attachment_id'] = $attach_id;
        }

        return $options;
    }

    private function normalize_csv_encoding(string $path): void {
        $contents = file_get_contents($path);
        if ($contents === false) {
            return;
        }

        $encoding = function_exists('mb_detect_encoding')
            ? mb_detect_encoding($contents, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true)
            : 'UTF-8';

        if ($encoding && strtoupper($encoding) !== 'UTF-8' && function_exists('mb_convert_encoding')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', $encoding);
        }

        file_put_contents($path, $contents);
    }

    private function sanitize_temperature($value): float {
        $temp = is_numeric($value) ? (float) $value : 1.0;
        if ($temp < 0) {
            $temp = 0;
        }
        if ($temp > 2) {
            $temp = 2;
        }
        return $temp;
    }

    private function sanitize_entry(array $entry, $key, array $existing = []): array {
        $id = isset($entry['id']) ? sanitize_key($entry['id']) : (is_string($key) ? sanitize_key($key) : '');
        if ($id === '') {
            $id = 'entry_' . wp_generate_uuid4();
        }

        $label = isset($entry['label']) ? sanitize_text_field($entry['label']) : (isset($existing['label']) ? sanitize_text_field($existing['label']) : '');
        $page_id = isset($entry['page_id']) ? absint($entry['page_id']) : (isset($existing['page_id']) ? absint($existing['page_id']) : 0);
        $page_slug = isset($entry['page_slug']) ? sanitize_title($entry['page_slug']) : (isset($existing['page_slug']) ? sanitize_title($existing['page_slug']) : '');
        $csv_attachment_id = isset($entry['csv_attachment_id'])
            ? absint($entry['csv_attachment_id'])
            : (isset($existing['csv_attachment_id']) ? absint($existing['csv_attachment_id']) : 0);

        return [
            'id' => $id,
            'label' => $label,
            'page_id' => $page_id,
            'page_slug' => $page_slug,
            'csv_attachment_id' => $csv_attachment_id,
        ];
    }

    private function is_entry_empty(array $entry): bool {
        return empty($entry['label']) && empty($entry['page_id']) && empty($entry['page_slug']) && empty($entry['csv_attachment_id']);
    }

    private function get_search_text(array $options): string {
        $defaults = $this->get_default_options();
        if (!empty($options['searching_text'])) {
            return $options['searching_text'];
        }
        return $defaults['searching_text'];
    }

    private function user_has_eligible_order(int $user_id): bool {
        if ($user_id <= 0 || !function_exists('wc_get_orders')) {
            return false;
        }

        $orders = wc_get_orders([
            'status' => ['wc-completed', 'wc-processing'],
            'customer_id' => $user_id,
            'limit' => 1,
            'return' => 'ids',
        ]);

        return !empty($orders);
    }

    private function render_form_markup(array $entry, array $options, int $page_id, string $nonce): string {
        $search_text = $this->get_search_text($options);

        ob_start();
        ?>
        <div class="csv-ai-lookup" data-entry="<?php echo esc_attr($entry['id']); ?>" data-nonce="<?php echo esc_attr($nonce); ?>" data-search-message="<?php echo esc_attr($search_text); ?>">
            <form class="csv-ai-lookup__form">
                <input type="hidden" name="page_id" value="<?php echo esc_attr($page_id); ?>">
                <label for="csv-ai-prompt" class="csv-ai-lookup__label"><?php esc_html_e('What would you like to celebrate or address?', 'csv-ai-lookup'); ?></label>
                <textarea id="csv-ai-prompt" name="prompt" rows="3" required placeholder="<?php esc_attr_e('Describe the occasion, reason, or milestone.', 'csv-ai-lookup'); ?>"></textarea>
                <button type="submit" class="csv-ai-lookup__submit"><?php esc_html_e('Find notes', 'csv-ai-lookup'); ?></button>
            </form>
            <div class="csv-ai-lookup__results" aria-live="polite"></div>
            <?php if (empty($entry['csv_attachment_id'])) : ?>
                <p class="csv-ai-lookup__notice"><?php esc_html_e('Note search is not configured for this page yet.', 'csv-ai-lookup'); ?></p>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    private function enqueue_for_entry(array $entry, array $options): void {
        $asset_url = plugins_url('assets', __FILE__);
        $version = '0.1.0';
        wp_register_style('csv-ai-lookup', $asset_url . '/css/csv-ai-lookup.css', [], $version);
        wp_register_script('csv-ai-lookup', $asset_url . '/js/csv-ai-lookup.js', [], $version, true);

        $search_text = $this->get_search_text($options);

        $data = [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE_ACTION),
            'pageId' => get_queried_object_id(),
            'strings' => [
                'thinking' => __('Finding notes...', 'csv-ai-lookup'),
                'error' => __('Something went wrong. Please try again.', 'csv-ai-lookup'),
                'missingPrompt' => __('Please enter a reason or milestone.', 'csv-ai-lookup'),
                'searching' => $search_text,
            ],
        ];

        wp_localize_script('csv-ai-lookup', 'CsvAiLookupData', $data);
        wp_enqueue_style('csv-ai-lookup');
        wp_enqueue_script('csv-ai-lookup');
    }

    public function render_settings_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        $options = $this->get_options();
        $entries = $options['entries'];
        if (empty($entries)) {
            $entries[] = $this->sanitize_entry([
                'id' => 'entry_' . time(),
                'label' => '',
                'page_id' => 0,
                'page_slug' => '',
                'csv_attachment_id' => 0,
            ], 'entry_' . time());
        }

        settings_errors('csv_ai_lookup_messages');
        $select_template = wp_dropdown_pages([
            'name' => self::OPTION_KEY . '[entries][__INDEX__][page_id]',
            'id' => 'csv-ai-page-__INDEX__',
            'echo' => 0,
            'show_option_none' => __('— Select —', 'csv-ai-lookup'),
            'option_none_value' => 0,
            'selected' => 0,
        ]);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('CSV-AI Lookup', 'csv-ai-lookup'); ?></h1>
            <form method="post" action="options.php" enctype="multipart/form-data">
                <?php settings_fields('csv_ai_lookup_options'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="csv-ai-api-key"><?php esc_html_e('OpenAI API Key', 'csv-ai-lookup'); ?></label></th>
                        <td>
                            <input type="password" id="csv-ai-api-key" name="<?php echo esc_attr(self::OPTION_KEY); ?>[api_key]" value="<?php echo esc_attr($options['api_key']); ?>" class="regular-text" autocomplete="off" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="csv-ai-model"><?php esc_html_e('Model', 'csv-ai-lookup'); ?></label></th>
                        <td>
                            <input type="text" id="csv-ai-model" name="<?php echo esc_attr(self::OPTION_KEY); ?>[model]" value="<?php echo esc_attr($options['model']); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="csv-ai-temperature"><?php esc_html_e('Temperature', 'csv-ai-lookup'); ?></label></th>
                        <td>
                            <input type="number" id="csv-ai-temperature" name="<?php echo esc_attr(self::OPTION_KEY); ?>[temperature]" value="<?php echo esc_attr($options['temperature']); ?>" min="0" max="2" step="0.1" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="csv-ai-searching-text"><?php esc_html_e('Searching Message', 'csv-ai-lookup'); ?></label></th>
                        <td>
                            <input type="text" id="csv-ai-searching-text" name="<?php echo esc_attr(self::OPTION_KEY); ?>[searching_text]" value="<?php echo esc_attr($options['searching_text']); ?>" class="regular-text" />
                            <p class="description"><?php esc_html_e('Shown on overlay while AI is finding notes.', 'csv-ai-lookup'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="csv-ai-purchase-message"><?php esc_html_e('Purchase Required Message', 'csv-ai-lookup'); ?></label></th>
                        <td>
                            <textarea id="csv-ai-purchase-message" name="<?php echo esc_attr(self::OPTION_KEY); ?>[purchase_required_message]" rows="3" class="large-text"><?php echo esc_textarea($options['purchase_required_message']); ?></textarea>
                            <p class="description"><?php esc_html_e('Shown when purchase is required but not met.', 'csv-ai-lookup'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Require Login', 'csv-ai-lookup'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[require_login]" value="1" <?php checked(!empty($options['require_login'])); ?> />
                                <?php esc_html_e('Users must be logged in to access protected search pages.', 'csv-ai-lookup'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Require Past Purchase', 'csv-ai-lookup'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[require_purchase]" value="1" <?php checked(!empty($options['require_purchase'])); ?> />
                                <?php esc_html_e('Users must have at least one completed or processing WooCommerce order.', 'csv-ai-lookup'); ?>
                            </label>
                            <p class="description"><?php esc_html_e('If enabled, login is implicitly required and non-logged users are redirected to My Account.', 'csv-ai-lookup'); ?></p>
                        </td>
                    </tr>
                </table>

                <h2><?php esc_html_e('Pages and CSV Files', 'csv-ai-lookup'); ?></h2>
                <p><?php esc_html_e('Add one entry per page you want to enable. Provide a label, select a page or slug fallback, and upload the CSV.', 'csv-ai-lookup'); ?></p>

                <table class="form-table" role="presentation" id="csv-ai-entries-table">
                    <tbody>
                    <?php foreach ($entries as $index => $entry) : ?>
                        <?php $entry_id = esc_attr($entry['id']); ?>
                        <tr class="csv-ai-entry" data-entry="<?php echo $entry_id; ?>">
                            <th scope="row"><?php esc_html_e('Entry', 'csv-ai-lookup'); ?></th>
                            <td>
                                <input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY); ?>[entries][<?php echo $entry_id; ?>][id]" value="<?php echo $entry_id; ?>" />
                                <input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY); ?>[entries][<?php echo $entry_id; ?>][csv_attachment_id]" value="<?php echo esc_attr($entry['csv_attachment_id']); ?>" />
                                <p>
                                    <label><?php esc_html_e('Label (e.g. Apple, Cucumber)', 'csv-ai-lookup'); ?></label><br />
                                    <input type="text" name="<?php echo esc_attr(self::OPTION_KEY); ?>[entries][<?php echo $entry_id; ?>][label]" value="<?php echo esc_attr($entry['label']); ?>" class="regular-text" />
                                </p>
                                <p>
                                    <label><?php esc_html_e('Page', 'csv-ai-lookup'); ?></label><br />
                                    <?php
                                    echo wp_dropdown_pages([
                                        'name' => self::OPTION_KEY . "[entries][$entry_id][page_id]",
                                        'id' => 'csv-ai-page-' . $entry_id,
                                        'echo' => 0,
                                        'show_option_none' => __('— Select —', 'csv-ai-lookup'),
                                        'option_none_value' => 0,
                                        'selected' => $entry['page_id'],
                                    ]);
                                    ?>
                                </p>
                                <p>
                                    <label for="csv-ai-slug-<?php echo $entry_id; ?>"><?php esc_html_e('Page Slug (fallback)', 'csv-ai-lookup'); ?></label><br />
                                    <input type="text" id="csv-ai-slug-<?php echo $entry_id; ?>" name="<?php echo esc_attr(self::OPTION_KEY); ?>[entries][<?php echo $entry_id; ?>][page_slug]" value="<?php echo esc_attr($entry['page_slug']); ?>" class="regular-text" />
                                </p>
                                <p>
                                    <label for="csv-ai-file-<?php echo $entry_id; ?>"><?php esc_html_e('CSV Upload', 'csv-ai-lookup'); ?></label><br />
                                    <input type="file" id="csv-ai-file-<?php echo $entry_id; ?>" name="csv_ai_lookup_files[<?php echo $entry_id; ?>]" accept=".csv,text/csv" />
                                    <input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY); ?>[entries][<?php echo $entry_id; ?>][csv_attachment_id]" value="<?php echo esc_attr($entry['csv_attachment_id']); ?>" />
                                    <?php if (!empty($entry['csv_attachment_id'])) : ?>
                                        <?php $file_url = wp_get_attachment_url($entry['csv_attachment_id']); ?>
                                        <div>
                                            <?php esc_html_e('Current file:', 'csv-ai-lookup'); ?>
                                            <?php if ($file_url) : ?>
                                                <a href="<?php echo esc_url($file_url); ?>" target="_blank" rel="noopener"><?php echo esc_html(basename($file_url)); ?></a>
                                            <?php else : ?>
                                                <?php echo esc_html__('Not available', 'csv-ai-lookup'); ?>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </p>
                                <p>
                                    <button type="button" class="button link-button csv-ai-remove-entry"><?php esc_html_e('Remove entry', 'csv-ai-lookup'); ?></button>
                                </p>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p><button type="button" class="button" id="csv-ai-add-entry"><?php esc_html_e('Add entry', 'csv-ai-lookup'); ?></button></p>

                <script type="text/template" id="csv-ai-entry-template">
                    <tr class="csv-ai-entry" data-entry="__INDEX__">
                        <th scope="row"><?php esc_html_e('Entry', 'csv-ai-lookup'); ?></th>
                        <td>
                            <input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY); ?>[entries][__INDEX__][id]" value="__INDEX__" />
                            <input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY); ?>[entries][__INDEX__][csv_attachment_id]" value="0" />
                            <p>
                                <label><?php esc_html_e('Label (e.g. Apple, Cucumber)', 'csv-ai-lookup'); ?></label><br />
                                <input type="text" name="<?php echo esc_attr(self::OPTION_KEY); ?>[entries][__INDEX__][label]" value="" class="regular-text" />
                            </p>
                            <p>
                                <label><?php esc_html_e('Page', 'csv-ai-lookup'); ?></label><br />
                                <?php echo str_replace('__INDEX__', '__INDEX__', $select_template); ?>
                            </p>
                            <p>
                                <label for="csv-ai-slug-__INDEX__"><?php esc_html_e('Page Slug (fallback)', 'csv-ai-lookup'); ?></label><br />
                                <input type="text" id="csv-ai-slug-__INDEX__" name="<?php echo esc_attr(self::OPTION_KEY); ?>[entries][__INDEX__][page_slug]" value="" class="regular-text" />
                            </p>
                            <p>
                                <label for="csv-ai-file-__INDEX__"><?php esc_html_e('CSV Upload', 'csv-ai-lookup'); ?></label><br />
                                <input type="file" id="csv-ai-file-__INDEX__" name="csv_ai_lookup_files[__INDEX__]" accept=".csv,text/csv" />
                            </p>
                            <p>
                                <button type="button" class="button link-button csv-ai-remove-entry"><?php esc_html_e('Remove entry', 'csv-ai-lookup'); ?></button>
                            </p>
                        </td>
                    </tr>
                </script>
                <script>
                    (function() {
                        const addButton = document.getElementById('csv-ai-add-entry');
                        const tableBody = document.querySelector('#csv-ai-entries-table tbody');
                        const template = document.getElementById('csv-ai-entry-template');

                        function generateId() {
                            return 'entry_' + Date.now() + '_' + Math.floor(Math.random() * 1000);
                        }

                        function addEntry() {
                            if (!template || !tableBody) return;
                            const html = template.innerHTML.replace(/__INDEX__/g, generateId());
                            const wrapper = document.createElement('tbody');
                            wrapper.innerHTML = html;
                            const row = wrapper.firstElementChild;
                            tableBody.appendChild(row);
                        }

                        function handleRemove(event) {
                            const btn = event.target.closest('.csv-ai-remove-entry');
                            if (!btn) return;
                            const row = btn.closest('.csv-ai-entry');
                            if (row) {
                                row.remove();
                            }
                        }

                        if (addButton) {
                            addButton.addEventListener('click', addEntry);
                        }
                        if (tableBody) {
                            tableBody.addEventListener('click', handleRemove);
                        }
                    })();
                </script>

                <?php submit_button(__('Save Settings', 'csv-ai-lookup')); ?>
            </form>
        </div>
        <?php
    }

    public function enqueue_assets(): void {
        if (!is_page()) {
            return;
        }

        $entry = $this->get_current_entry();
        if (!$entry) {
            return;
        }

        $options = $this->get_options();
        $this->enqueue_for_entry($entry, $options);
    }

    public function inject_form($content) {
        if (!is_page()) {
            return $content;
        }

        if ($this->access_denied) {
            return $this->render_access_denied_message($content);
        }

        if (has_shortcode($content, 'csv_ai_lookup') || self::$manual_rendered === true) {
            return $content;
        }

        $entry = $this->get_current_entry();
        if (!$entry) {
            return $content;
        }

        $current_page_id = get_queried_object_id();
        $nonce = wp_create_nonce(self::NONCE_ACTION);

        $options = $this->get_options();
        $this->enqueue_for_entry($entry, $options);
        $form = $this->render_form_markup($entry, $options, $current_page_id, $nonce);

        if ($this->access_denied) {
            return $form;
        }

        return $content . $form;
    }

    public function handle_ajax(): void {
        if ($this->access_denied) {
            wp_send_json_error(['message' => __('Access denied.', 'csv-ai-lookup')], 403);
        }

        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        $prompt = isset($_POST['prompt']) ? trim(wp_unslash($_POST['prompt'])) : '';
        $prompt = wp_strip_all_tags($prompt);

        if ($prompt === '') {
            wp_send_json_error(['message' => __('Prompt is required.', 'csv-ai-lookup')], 400);
        }

        $page_id = isset($_POST['page_id']) ? absint($_POST['page_id']) : 0;
        $post = $page_id ? get_post($page_id) : null;
        $resolved_entry = $this->find_entry_by_page($page_id, $post ? $post->post_name : '');
        if (!$resolved_entry) {
            wp_send_json_error(['message' => __('Invalid page for lookup.', 'csv-ai-lookup')], 400);
        }

        $options = $this->get_options();
        $config = $resolved_entry;

        if (!$config || empty($config['csv_attachment_id'])) {
            wp_send_json_error(['message' => __('CSV not configured for this page.', 'csv-ai-lookup')], 400);
        }

        $csv_path = get_attached_file($config['csv_attachment_id']);
        if (!$csv_path || !file_exists($csv_path)) {
            wp_send_json_error(['message' => __('CSV file is missing.', 'csv-ai-lookup')], 400);
        }

        $csv_content = file_get_contents($csv_path);
        if ($csv_content === false) {
            wp_send_json_error(['message' => __('Unable to read CSV file.', 'csv-ai-lookup')], 400);
        }

        $api_key = trim($options['api_key']);
        if ($api_key === '') {
            wp_send_json_error(['message' => __('API key is not configured.', 'csv-ai-lookup')], 400);
        }

        $body = $this->build_openai_body($prompt, $csv_content, $options['model'], $options['temperature']);

        $response = wp_remote_post('https://api.openai.com/v1/chat/completions', [
            'timeout' => 45,
            'headers' => [
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type' => 'application/json',
            ],
            'body' => wp_json_encode($body),
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 500);
        }

        $code = wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);

        if ($code >= 400) {
            wp_send_json_error(['message' => __('AI request failed.', 'csv-ai-lookup'), 'details' => $raw_body], 500);
        }

        $decoded = json_decode($raw_body, true);
        if (!is_array($decoded) || empty($decoded['choices'][0]['message']['content'])) {
            wp_send_json_error(['message' => __('Unexpected AI response.', 'csv-ai-lookup')], 500);
        }

        $content = json_decode($decoded['choices'][0]['message']['content'], true);
        if (!is_array($content) || empty($content['recommendations'])) {
            wp_send_json_error(['message' => __('AI did not return recommendations.', 'csv-ai-lookup')], 500);
        }

        wp_send_json_success(['recommendations' => $content['recommendations']]);
    }

    private function build_openai_body(string $prompt, string $csv_content, string $model, float $temperature): array {
        $schema = [
            'type' => 'object',
            'properties' => [
                'recommendations' => [
                    'type' => 'array',
                    'minItems' => 3,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'recommended_note' => ['type' => 'string'],
                            'note_type' => ['type' => 'string'],
                            'recommended_accomplishment' => ['type' => 'string'],
                            'child_age' => ['type' => 'integer', 'minimum' => 2, 'maximum' => 12],
                            'reasoning' => ['type' => 'string'],
                        ],
                        'required' => ['recommended_note', 'note_type', 'recommended_accomplishment', 'child_age', 'reasoning'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['recommendations'],
            'additionalProperties' => false,
        ];

        $system = 'You are a child psychologist. A parent is asking you for advice which note of the provided selection is the most appropriate to present to my child based on the following user prompt.';
        $instructions = "Use only the provided CSV data. Provide a minimum of 3 potentially fitting notes. Return the exact text of the note; do not edit or correct typos. Provide a brief reasoning for why the note may be appropriate, given the user prompt. Use the response schema provided.";

        $messages = [
            [
                'role' => 'system',
                'content' => $system . ' ' . $instructions,
            ],
            [
                'role' => 'user',
                'content' => "User prompt: {$prompt}\n\nCSV data:\n{$csv_content}",
            ],
        ];

        return [
            'model' => $model,
            'temperature' => $temperature,
            'messages' => $messages,
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'note_recommendations',
                    'schema' => $schema,
                    'strict' => true,
                ],
            ],
        ];
    }

    public function get_current_entry(): ?array {
        if (!is_singular('page')) {
            return null;
        }

        $page_id = get_queried_object_id();
        $post = get_post($page_id);
        if (!$post) {
            return null;
        }

        return $this->find_entry_by_page($page_id, $post->post_name);
    }

    private function find_entry_by_page(int $page_id, string $post_name): ?array {
        $options = $this->get_options();
        if (empty($options['entries'])) {
            return null;
        }

        foreach ($options['entries'] as $entry) {
            if (!empty($entry['page_id']) && (int) $entry['page_id'] === (int) $page_id) {
                return $entry;
            }
            if (!empty($entry['page_slug']) && $post_name === $entry['page_slug']) {
                return $entry;
            }
        }

        return null;
    }

    public function find_entry_by_id(string $id): ?array {
        $options = $this->get_options();
        foreach ($options['entries'] as $entry) {
            if (!empty($entry['id']) && $entry['id'] === $id) {
                return $entry;
            }
        }
        return null;
    }

    private function find_entry_by_slug_attr(string $slug): ?array {
        $options = $this->get_options();
        foreach ($options['entries'] as $entry) {
            if (!empty($entry['page_slug']) && $entry['page_slug'] === $slug) {
                return $entry;
            }
        }
        return null;
    }

    public function shortcode(array $atts): string {
        $atts = shortcode_atts([
            'entry_id' => '',
            'slug' => '',
        ], $atts, 'csv_ai_lookup');

        $entry = null;
        $options = $this->get_options();

        if (!empty($atts['entry_id'])) {
            $entry = $this->find_entry_by_id(sanitize_key($atts['entry_id']));
        }

        if (!$entry && !empty($atts['slug'])) {
            $entry = $this->find_entry_by_slug_attr(sanitize_title($atts['slug']));
        }

        if (!$entry) {
            $entry = $this->get_current_entry();
        }

        if (!$entry) {
            return '';
        }

        $page_id = get_queried_object_id();
        $nonce = wp_create_nonce(self::NONCE_ACTION);
        $this->enqueue_for_entry($entry, $options);
        self::$manual_rendered = true;
        if ($this->access_denied) {
            return $this->render_access_denied_message('');
        }
        return $this->render_form_markup($entry, $options, $page_id, $nonce);
    }

    public function render_block(array $attributes, string $content): string {
        $options = $this->get_options();
        $entry = null;

        if (!empty($attributes['entryId'])) {
            $entry = $this->find_entry_by_id(sanitize_key($attributes['entryId']));
        }

        if (!$entry) {
            $entry = $this->get_current_entry();
        }

        if (!$entry) {
            return '';
        }

        $page_id = get_queried_object_id();
        $nonce = wp_create_nonce(self::NONCE_ACTION);
        $this->enqueue_for_entry($entry, $options);
        self::$manual_rendered = true;
        if ($this->access_denied) {
            return $this->render_access_denied_message('');
        }
        return $this->render_form_markup($entry, $options, $page_id, $nonce);
    }

    public function enforce_access_control(): void {
        if (!is_page()) {
            return;
        }

        $entry = $this->get_current_entry();
        if (!$entry) {
            return;
        }

        $options = $this->get_options();
        $require_login = !empty($options['require_login']);
        $require_purchase = !empty($options['require_purchase']);
        if ($require_purchase) {
            $require_login = true;
        }

        if ($require_login && !is_user_logged_in()) {
            if (function_exists('wc_get_page_permalink')) {
                wp_safe_redirect(wc_get_page_permalink('myaccount'));
                exit;
            }
            return;
        }

        if ($require_purchase && is_user_logged_in()) {
            $user_id = get_current_user_id();
            if (!$this->user_has_eligible_order($user_id)) {
                $this->access_denied = true;
                add_filter('the_content', [$this, 'render_access_denied_message'], 1);
            }
        }
    }

    public function render_access_denied_message($content) {
        $options = $this->get_options();
        $raw = isset($options['purchase_required_message']) ? $options['purchase_required_message'] : '';
        $lines = array_map('trim', explode("\n", $raw));
        $escaped = array_map('esc_html', array_filter($lines));
        $message_text = implode('<br />', $escaped);
        if ($message_text === '') {
            $message_text = esc_html__('Please make a purchase to access these resources.', 'csv-ai-lookup');
        }
        $message = '<div class="csv-ai-lookup__notice">' . $message_text . '</div>';
        return $message;
    }

    public function register_widget(): void {
        if (!class_exists('WP_Widget')) {
            return;
        }
        register_widget('CSV_AI_Lookup_Widget');
    }

    public function register_elementor_widget($widgets_manager): void {
        if (!class_exists('\\Elementor\\Widget_Base')) {
            return;
        }

        if (!class_exists('CSV_AI_Lookup_Elementor_Widget')) {
            return;
        }

        $widgets_manager->register(new CSV_AI_Lookup_Elementor_Widget());
    }

    public function register_block(): void {
        if (!function_exists('register_block_type')) {
            return;
        }

        $asset_url = plugins_url('assets', __FILE__);
        $version = '0.1.0';
        wp_register_script(
            'csv-ai-lookup-block',
            $asset_url . '/js/csv-ai-lookup-block.js',
            ['wp-blocks', 'wp-element', 'wp-editor', 'wp-components', 'wp-i18n'],
            $version,
            true
        );

        $options = $this->get_options();
        $entries = [];
        foreach ($options['entries'] as $entry) {
            $entries[] = [
                'id' => $entry['id'],
                'label' => $entry['label'] ?: $entry['id'],
            ];
        }
        wp_localize_script('csv-ai-lookup-block', 'CSVAILookupBlockData', [
            'entries' => $entries,
        ]);

        register_block_type('csv-ai-lookup/form', [
            'api_version' => 2,
            'editor_script' => 'csv-ai-lookup-block',
            'render_callback' => [$this, 'render_block'],
            'attributes' => [
                'entryId' => [
                    'type' => 'string',
                    'default' => '',
                ],
            ],
        ]);
    }
}

register_activation_hook(__FILE__, ['CSV_AI_Lookup', 'activate']);
CSV_AI_Lookup::instance();

add_action('elementor/init', function () {
    if (!class_exists('\\Elementor\\Widget_Base')) {
        return;
    }
    if (class_exists('CSV_AI_Lookup_Elementor_Widget')) {
        return;
    }

    class CSV_AI_Lookup_Elementor_Widget extends \Elementor\Widget_Base {
        public function get_name() {
            return 'csv_ai_lookup';
        }

        public function get_title() {
            return __('CSV-AI Lookup', 'csv-ai-lookup');
        }

        public function get_icon() {
            return 'eicon-search';
        }

        public function get_categories() {
            return ['general'];
        }

        protected function register_controls() {
            $plugin = CSV_AI_Lookup::instance();
            $options = $plugin->get_options();
            $choices = [];
            foreach ($options['entries'] as $entry) {
                $choices[$entry['id']] = $entry['label'] ?: $entry['id'];
            }

            $this->start_controls_section('content_section', [
                'label' => __('Settings', 'csv-ai-lookup'),
                'tab' => \Elementor\Controls_Manager::TAB_CONTENT,
            ]);

            $this->add_control('entry_id', [
                'label' => __('Entry', 'csv-ai-lookup'),
                'type' => \Elementor\Controls_Manager::SELECT,
                'options' => $choices,
                'default' => '',
            ]);

            $this->end_controls_section();
        }

        protected function render() {
            $plugin = CSV_AI_Lookup::instance();
            $entry_id = $this->get_settings_for_display('entry_id');

            $entry = null;
            if (!empty($entry_id)) {
                $entry = $plugin->find_entry_by_id($entry_id);
            }
            if (!$entry) {
                $entry = $plugin->get_current_entry();
            }
            if (!$entry) {
                echo esc_html__('CSV-AI Lookup: No entry configured.', 'csv-ai-lookup');
                return;
            }

            $options = $plugin->get_options();
            $page_id = get_queried_object_id();
            $nonce = wp_create_nonce(CSV_AI_Lookup::NONCE_ACTION);
            $plugin->enqueue_for_entry($entry, $options);
            CSV_AI_Lookup::$manual_rendered = true;
            echo $plugin->render_form_markup($entry, $options, $page_id, $nonce);
        }
    }
});

class CSV_AI_Lookup_Widget extends WP_Widget {
    public function __construct() {
        parent::__construct(
            'csv_ai_lookup_widget',
            __('CSV-AI Lookup', 'csv-ai-lookup'),
            ['description' => __('Render the CSV-AI Lookup form.', 'csv-ai-lookup')]
        );
    }

    public function widget($args, $instance) {
        $plugin = CSV_AI_Lookup::instance();
        $options = $plugin->get_options();
        $entry_id = isset($instance['entry_id']) ? sanitize_key($instance['entry_id']) : '';
        $entry = $entry_id ? $plugin->find_entry_by_id($entry_id) : $plugin->get_current_entry();

        if (!$entry) {
            return;
        }

        $page_id = get_queried_object_id();
        $nonce = wp_create_nonce(CSV_AI_Lookup::NONCE_ACTION);

        echo $args['before_widget'];
        $plugin->enqueue_for_entry($entry, $options);
        CSV_AI_Lookup::$manual_rendered = true;
        echo $plugin->render_form_markup($entry, $options, $page_id, $nonce);
        echo $args['after_widget'];
    }

    public function form($instance) {
        $plugin = CSV_AI_Lookup::instance();
        $options = $plugin->get_options();
        $entry_id = isset($instance['entry_id']) ? $instance['entry_id'] : '';
        ?>
        <p>
            <label for="<?php echo esc_attr($this->get_field_id('entry_id')); ?>"><?php esc_html_e('Entry', 'csv-ai-lookup'); ?></label>
            <select class="widefat" id="<?php echo esc_attr($this->get_field_id('entry_id')); ?>" name="<?php echo esc_attr($this->get_field_name('entry_id')); ?>">
                <option value=""><?php esc_html_e('Current page match', 'csv-ai-lookup'); ?></option>
                <?php foreach ($options['entries'] as $entry) : ?>
                    <option value="<?php echo esc_attr($entry['id']); ?>" <?php selected($entry_id, $entry['id']); ?>>
                        <?php echo esc_html($entry['label'] ?: $entry['id']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </p>
        <?php
    }

    public function update($new_instance, $old_instance) {
        $instance = [];
        $instance['entry_id'] = !empty($new_instance['entry_id']) ? sanitize_key($new_instance['entry_id']) : '';
        return $instance;
    }
}
