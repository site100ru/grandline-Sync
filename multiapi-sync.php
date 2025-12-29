<?php
/**
 * Plugin Name: grandline Sync
 * Description: Синхронизация товаров grandline в WooCommerce
 * Version: 1.1
 * Author: Sidorov
 */

if (!defined('ABSPATH')) exit;

class GrandLine_Sync {
    
    private $base_url = 'https://client.grandline.ru/go/api/public';
    
    public function __construct() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_scripts']);
        add_action('wp_ajax_gl_sync_products', [$this, 'ajax_sync_products']);
        add_action('wp_ajax_gl_sync_prices', [$this, 'ajax_sync_prices']);
        
        // Автосинхронизация цен
        add_action('gl_auto_sync_prices', [$this, 'auto_sync_prices']);
        
        // Регистрация крон события
        $this->setup_cron();
    }
    
    public function enqueue_admin_scripts($hook) {
        if ($hook !== 'toplevel_page_grandline-sync') {
            return;
        }
        
        wp_enqueue_script('jquery');
        wp_localize_script('jquery', 'glSync', [
            'nonce' => wp_create_nonce('gl_sync_nonce'),
            'ajaxurl' => admin_url('admin-ajax.php')
        ]);
    }
    
    private function setup_cron() {
        $interval = get_option('gl_sync_interval', 'hourly');
        $scheduled = wp_next_scheduled('gl_auto_sync_prices');
        
        // Перенастраиваем крон если интервал изменился
        if ($scheduled) {
            wp_unschedule_event($scheduled, 'gl_auto_sync_prices');
        }
        
        if (get_option('gl_auto_sync_enabled')) {
            wp_schedule_event(time(), $interval, 'gl_auto_sync_prices');
        }
    }
    
    public function add_admin_menu() {
        add_menu_page(
            'Grand Line Sync',
            'Grand Line',
            'manage_options',
            'grandline-sync',
            [$this, 'admin_page'],
            'dashicons-update'
        );
    }
    
    public function register_settings() {
        register_setting('gl_settings', 'gl_api_key');
        register_setting('gl_settings', 'gl_branch_id');
        register_setting('gl_settings', 'gl_agreement_id');
        register_setting('gl_settings', 'gl_sync_interval');
        register_setting('gl_settings', 'gl_auto_sync_enabled');
        register_setting('gl_settings', 'gl_products_limit');
    }
    
    public function admin_page() {
        ?>
        <div class="wrap">
            <h1>Синхронизация Grand Line</h1>
            
            <!-- Настройки -->
            <div class="card">
                <h2>Настройки API</h2>
                <form method="post" action="options.php">
                    <?php settings_fields('gl_settings'); ?>
                    
                    <table class="form-table">
                        <tr>
                            <th>API ключ *</th>
                            <td>
                                <input type="text" name="gl_api_key" 
                                       value="<?php echo esc_attr(get_option('gl_api_key')); ?>" 
                                       class="regular-text" required>
                                <p class="description">Обязательное поле для загрузки товаров</p>
                            </td>
                        </tr>
                        <tr>
                            <th>Branch ID</th>
                            <td>
                                <input type="text" name="gl_branch_id" 
                                       value="<?php echo esc_attr(get_option('gl_branch_id')); ?>" 
                                       class="regular-text">
                                <p class="description">Нужен для получения цен (необязательно)</p>
                            </td>
                        </tr>
                        <tr>
                            <th>Agreement ID</th>
                            <td>
                                <input type="text" name="gl_agreement_id" 
                                       value="<?php echo esc_attr(get_option('gl_agreement_id')); ?>" 
                                       class="regular-text">
                                <p class="description">Нужен для получения цен (необязательно)</p>
                            </td>
                        </tr>
                        <tr>
                            <th>Количество товаров для загрузки</th>
                            <td>
                                <input type="number" name="gl_products_limit" 
                                       value="<?php echo esc_attr(get_option('gl_products_limit', 0)); ?>" 
                                       class="regular-text" min="0" step="1">
                                <p class="description">
                                    0 = загрузить все товары<br>
                                    Например: 100 = загрузить первые 100 товаров
                                </p>
                            </td>
                        </tr>
                    </table>
                    
                    <h2>Автосинхронизация цен</h2>
                    <table class="form-table">
                        <tr>
                            <th>Включить автообновление</th>
                            <td>
                                <label>
                                    <input type="checkbox" name="gl_auto_sync_enabled" value="1" 
                                           <?php checked(get_option('gl_auto_sync_enabled'), 1); ?>>
                                    Автоматически обновлять цены
                                </label>
                                <p class="description">Работает только если указаны Branch ID и Agreement ID</p>
                            </td>
                        </tr>
                        <tr>
                            <th>Частота обновления</th>
                            <td>
                                <select name="gl_sync_interval">
                                    <option value="hourly" <?php selected(get_option('gl_sync_interval'), 'hourly'); ?>>Каждый час</option>
                                    <option value="twicedaily" <?php selected(get_option('gl_sync_interval'), 'twicedaily'); ?>>Два раза в день</option>
                                    <option value="daily" <?php selected(get_option('gl_sync_interval'), 'daily'); ?>>Раз в день</option>
                                </select>
                            </td>
                        </tr>
                    </table>
                    
                    <?php submit_button('Сохранить настройки'); ?>
                </form>
            </div>
            
            <!-- Ручная синхронизация -->
            <div class="card" style="margin-top: 20px;">
                <h2>Ручная синхронизация</h2>
                <p>
                    <button class="button button-primary" id="sync-products">
                        Синхронизировать товары
                    </button>
                    <button class="button button-large" id="sync-prices" 
                            <?php echo (empty(get_option('gl_branch_id')) || empty(get_option('gl_agreement_id'))) ? 'disabled' : ''; ?>>
                        Обновить только цены
                    </button>
                </p>
                <?php if (empty(get_option('gl_branch_id')) || empty(get_option('gl_agreement_id'))): ?>
                    <p style="color: #dc3232;">
                        Для обновления цен нужно указать Branch ID и Agreement ID в настройках
                    </p>
                <?php endif; ?>
                <div id="sync-log" style="margin-top: 20px;"></div>
            </div>
            
            <!-- Статистика -->
            <div class="card" style="margin-top: 20px;">
                <h2>Статистика</h2>
                <?php
                // Получаем общее количество товаров Grand Line в базе
                $args = array(
                    'post_type' => 'product',
                    'posts_per_page' => -1,
                    'fields' => 'ids',
                    'meta_query' => array(
                        array(
                            'key' => '_sku',
                            'value' => '',
                            'compare' => '!='
                        )
                    )
                );
                $products = new WP_Query($args);
                $total_products_in_db = $products->found_posts;
                ?>
                <table class="widefat">
                    <tr>
                        <td><strong>Всего товаров Grand Line в базе:</strong></td>
                        <td><?php echo $total_products_in_db; ?></td>
                    </tr>
                    <tr>
                        <td><strong>Загружено в последней синхронизации:</strong></td>
                        <td><?php echo get_option('gl_last_sync_count', 0); ?></td>
                    </tr>
                    <tr>
                        <td><strong>Последняя синхронизация товаров:</strong></td>
                        <td><?php echo get_option('gl_last_products_sync', 'Никогда'); ?></td>
                    </tr>
                    <tr>
                        <td><strong>Последнее обновление цен:</strong></td>
                        <td><?php echo get_option('gl_last_prices_sync', 'Никогда'); ?></td>
                    </tr>
                    <tr>
                        <td><strong>Лимит загрузки:</strong></td>
                        <td>
                            <?php 
                            $limit = get_option('gl_products_limit', 0);
                            echo $limit > 0 ? $limit . ' товаров' : 'Без ограничений';
                            ?>
                        </td>
                    </tr>
                </table>
            </div>
        </div>
        
        <script>
        jQuery(document).ready(function($) {
            let isRunning = false;
            
            function log(msg, type = 'info') {
                const colors = {
                    info: '#0073aa',
                    success: '#46b450',
                    error: '#dc3232',
                    warning: '#ffb900'
                };
                $('#sync-log').prepend(
                    '<div style="padding: 10px; margin: 5px 0; background: ' + colors[type] + '20; border-left: 3px solid ' + colors[type] + '">' +
                    '<strong>' + new Date().toLocaleTimeString() + ':</strong> ' + msg +
                    '</div>'
                );
            }
            
            $('#sync-products').click(function() {
                if (isRunning) {
                    alert('Синхронизация уже запущена!');
                    return;
                }
                
                const limit = <?php echo intval(get_option('gl_products_limit', 0)); ?>;
                let confirmMsg = 'Начать синхронизацию товаров?\n\n';
                if (limit > 0) {
                    confirmMsg += 'Будет загружено первых ' + limit + ' товаров.\n\n';
                } else {
                    confirmMsg += 'Будут загружены ВСЕ товары.\n\n';
                }
                confirmMsg += 'Это может занять несколько минут.';
                
                if (!confirm(confirmMsg)) return;
                
                isRunning = true;
                $(this).prop('disabled', true).text('Синхронизация...');
                $('#sync-log').html('');
                
                if (limit > 0) {
                    log('Запуск синхронизации (лимит: ' + limit + ' товаров)...', 'info');
                } else {
                    log('Запуск полной синхронизации товаров...', 'info');
                }
                
                $.post(ajaxurl, {
                    action: 'gl_sync_products',
                    nonce: glSync.nonce
                }, function(response) {
                    isRunning = false;
                    $('#sync-products').prop('disabled', false).text('Синхронизировать товары');
                    
                    if (response.success) {
                        log(response.data.message, 'success');
                        setTimeout(() => location.reload(), 2000);
                    } else {
                        log('Ошибка: ' + response.data.message, 'error');
                    }
                }).fail(function() {
                    isRunning = false;
                    $('#sync-products').prop('disabled', false).text('Синхронизировать товары');
                    log('Ошибка соединения с сервером', 'error');
                });
            });
            
            $('#sync-prices').click(function() {
                if (isRunning) {
                    alert('Синхронизация уже запущена!');
                    return;
                }
                
                if ($(this).prop('disabled')) {
                    alert('Для обновления цен нужно указать Branch ID и Agreement ID в настройках');
                    return;
                }
                
                isRunning = true;
                $(this).prop('disabled', true).text('Обновление...');
                $('#sync-log').html('');
                
                log('Обновление цен...', 'info');
                
                $.post(ajaxurl, {
                    action: 'gl_sync_prices',
                    nonce: glSync.nonce
                }, function(response) {
                    isRunning = false;
                    $('#sync-prices').prop('disabled', false).text('Обновить только цены');
                    
                    if (response.success) {
                        log(response.data.message, 'success');
                        setTimeout(() => location.reload(), 2000);
                    } else {
                        log('Ошибка: ' + response.data.message, 'error');
                    }
                }).fail(function() {
                    isRunning = false;
                    $('#sync-prices').prop('disabled', false).text('Обновить только цены');
                    log('Ошибка соединения', 'error');
                });
            });
        });
        </script>
        
        <style>
        .card { 
            background: white; 
            padding: 20px; 
            box-shadow: 0 1px 3px rgba(0,0,0,0.1); 
            border-radius: 4px;
        }
        #sync-log {
            max-height: 400px;
            overflow-y: auto;
        }
        </style>
        <?php
    }
    
    // AJAX: Синхронизация товаров
    public function ajax_sync_products() {
        // Проверка прав доступа
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Недостаточно прав']);
        }
        
        // Проверка nonce
        check_ajax_referer('gl_sync_nonce', 'nonce');
        
        $api_key = get_option('gl_api_key');
        if (empty($api_key)) {
            wp_send_json_error(['message' => 'API ключ не указан']);
        }
        
        set_time_limit(0);
        
        $offset = 0;
        $limit = 100;
        $total_synced = 0;
        $products_limit = intval(get_option('gl_products_limit', 0));
        
        do {
            $url = $this->base_url . '/nomenclatures?api_key=' . urlencode($api_key) . 
                   '&limit=' . $limit . '&offset=' . $offset;
            
            $response = wp_remote_get($url, ['timeout' => 60]);
            
            if (is_wp_error($response)) {
                wp_send_json_error(['message' => $response->get_error_message()]);
            }
            
            $data = json_decode(wp_remote_retrieve_body($response), true);
            $items = $data['items'] ?? [];
            
            foreach ($items as $product_data) {
                // Проверяем лимит
                if ($products_limit > 0 && $total_synced >= $products_limit) {
                    break 2; // Выходим из обоих циклов
                }
                
                $this->create_or_update_product($product_data);
                $total_synced++;
            }
            
            $offset += $limit;
            
            // Прерываем если достигли лимита или нет больше товаров
        } while (count($items) >= $limit && ($products_limit == 0 || $total_synced < $products_limit));
        
        update_option('gl_last_products_sync', current_time('d.m.Y H:i'));
        update_option('gl_last_sync_count', $total_synced);
        
        // Проверяем есть ли данные для цен
        $branch_id = get_option('gl_branch_id');
        $agreement_id = get_option('gl_agreement_id');
        
        if (!empty($branch_id) && !empty($agreement_id)) {
            // Обновляем цены только если заданы параметры
            $this->sync_prices_internal();
            wp_send_json_success(['message' => "Синхронизировано {$total_synced} товаров с ценами"]);
        } else {
            wp_send_json_success(['message' => "Синхронизировано {$total_synced} товаров (без цен)"]);
        }
    }
    
    // AJAX: Обновление цен
    public function ajax_sync_prices() {
        // Проверка прав доступа
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Недостаточно прав']);
        }
        
        // Проверка nonce
        check_ajax_referer('gl_sync_nonce', 'nonce');
        
        $result = $this->sync_prices_internal();
        
        if ($result['success']) {
            wp_send_json_success(['message' => $result['message']]);
        } else {
            wp_send_json_error(['message' => $result['message']]);
        }
    }
    
    // Внутренняя функция обновления цен
    private function sync_prices_internal() {
        $api_key = get_option('gl_api_key');
        $branch_id = get_option('gl_branch_id');
        $agreement_id = get_option('gl_agreement_id');
        
        if (empty($api_key) || empty($branch_id) || empty($agreement_id)) {
            return [
                'success' => false,
                'message' => 'Не заданы API ключ, Branch ID или Agreement ID'
            ];
        }
        
        $offset = 0;
        $limit = 5000;
        $total_updated = 0;
        
        do {
            $url = $this->base_url . '/v2/prices/?api_key=' . urlencode($api_key) . 
                   '&branch_id_1c=' . urlencode($branch_id) . 
                   '&agreement_id_1c=' . urlencode($agreement_id) . 
                   '&limit=' . $limit . '&offset=' . $offset;
            
            $response = wp_remote_get($url, ['timeout' => 60]);
            
            if (is_wp_error($response)) {
                return [
                    'success' => false,
                    'message' => $response->get_error_message()
                ];
            }
            
            $data = json_decode(wp_remote_retrieve_body($response), true);
            $items = $data['items'] ?? [];
            
            foreach ($items as $price_data) {
                $product_id = wc_get_product_id_by_sku($price_data['nomenclature_id']);
                if ($product_id) {
                    $this->update_product_price($product_id, $price_data);
                    $total_updated++;
                }
            }
            
            $offset += $limit;
            
        } while (count($items) >= $limit);
        
        update_option('gl_last_prices_sync', current_time('d.m.Y H:i'));
        
        return [
            'success' => true,
            'message' => "Обновлено {$total_updated} цен"
        ];
    }
    
    // Создание/обновление товара
    private function create_or_update_product($data) {
        $product_id = wc_get_product_id_by_sku($data['id_1c']);
        
        if ($product_id) {
            $product = wc_get_product($product_id);
        } else {
            $product = new WC_Product_Simple();
        }
        
        // Основные данные
        $product->set_name($data['full_name'] ?? 'Без названия');
        $product->set_sku($data['id_1c']);
        
        // Описание
        $desc_parts = [];
        if (!empty($data['color'])) $desc_parts[] = "Цвет: {$data['color']}";
        if (!empty($data['surface'])) $desc_parts[] = "Поверхность: {$data['surface']}";
        if (!empty($data['thickness'])) $desc_parts[] = "Толщина: {$data['thickness']}";
        if (!empty($data['weight'])) $desc_parts[] = "Вес: {$data['weight']}";
        $product->set_description(implode("\n", $desc_parts));
        
        // Мета-данные
        $product->update_meta_data('_gl_code', $data['code_1c'] ?? '');
        $product->update_meta_data('_gl_color', $data['color'] ?? '');
        $product->update_meta_data('_gl_surface', $data['surface'] ?? '');
        $product->update_meta_data('_gl_thickness', $data['thickness'] ?? '');
        $product->update_meta_data('_gl_weight', $data['weight'] ?? '');
        
        $product->save();
        
        // Загружаем изображение
        $this->sync_product_image($product->get_id(), $data['id_1c']);
        
        return $product->get_id();
    }
    
    // Загрузка изображения
    private function sync_product_image($product_id, $nomenclature_uid) {
        // Пропускаем если уже есть изображение
        if (has_post_thumbnail($product_id)) {
            return;
        }
        
        $api_key = get_option('gl_api_key');
        $url = $this->base_url . '/catalog/get-nomenclature-files/' . $nomenclature_uid . '/?api_key=' . urlencode($api_key);
        
        $response = wp_remote_get($url, ['timeout' => 30]);
        if (is_wp_error($response)) return;
        
        $files = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($files)) return;
        
        foreach ($files as $file) {
            $is_image = stripos($file['file_type_name'], 'изобр') !== false ||
                       preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $file['link']);
            
            if ($is_image) {
                $image_id = $this->upload_image($file['link'], $product_id);
                if ($image_id) {
                    set_post_thumbnail($product_id, $image_id);
                    break;
                }
            }
        }
    }
    
    // Загрузка файла изображения
    private function upload_image($image_url, $product_id) {
        require_once(ABSPATH . 'wp-admin/includes/media.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        
        $tmp = download_url($image_url);
        if (is_wp_error($tmp)) return false;
        
        $file_array = [
            'name' => basename(parse_url($image_url, PHP_URL_PATH)),
            'tmp_name' => $tmp
        ];
        
        $id = media_handle_sideload($file_array, $product_id);
        @unlink($tmp);
        
        return is_wp_error($id) ? false : $id;
    }
    
    // Обновление цены товара
    private function update_product_price($product_id, $price_data) {
        $product = wc_get_product($product_id);
        if (!$product) return;
        
        $regular_price = floatval($price_data['price']);
        $discount_price = floatval($price_data['discountPrice']);
        
        $product->set_regular_price($regular_price);
        
        if ($discount_price > 0 && $discount_price < $regular_price) {
            $product->set_sale_price($discount_price);
        } else {
            $product->set_sale_price('');
        }
        
        $product->save();
    }
    
    // Автоматическое обновление цен по крону
    public function auto_sync_prices() {
        if (get_option('gl_auto_sync_enabled')) {
            $this->sync_prices_internal();
        }
    }
}

// Инициализация
new GrandLine_Sync();

// Деактивация - очищаем крон
register_deactivation_hook(__FILE__, function() {
    wp_clear_scheduled_hook('gl_auto_sync_prices');
});