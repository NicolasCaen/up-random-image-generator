<?php
/**
 * Plugin Name: UP Random Image Generator
 * Description: Choisit une image aléatoire depuis un dossier pour usage interne, et peut définir une image mise en avant aléatoire si absente.
 * Version: 1.0.0
 * Author: GEHIN Nicolas
 * Text Domain: up-random-image-generator
 */

if (!defined('ABSPATH')) {
    exit;
}


class Random_Image_Generator {
    const OPTION_KEY = 'up_rig_options';
    
    private $plugin_path;
    private $plugin_url;
    private $images_dir;
    
    public function __construct() {
        $this->plugin_path = plugin_dir_path(__FILE__);
        $this->plugin_url = plugin_dir_url(__FILE__);
        $this->images_dir = $this->plugin_path . 'images/';
        
        // Créer le dossier images s'il n'existe pas
        if (!file_exists($this->images_dir)) {
            wp_mkdir_p($this->images_dir);
        }
        
        // Hooks
        add_action('init', array($this, 'register_endpoint'));
        add_action('template_redirect', array($this, 'handle_request'));
        add_shortcode('random_image', array($this, 'shortcode_handler'));
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', [$this, 'register_settings']);
        add_action('save_post', [$this, 'maybe_set_random_featured_image'], 20, 3);
        add_action('wp_ajax_up_rig_clear_thumbnails', [$this, 'ajax_clear_thumbnails']);
        add_action('wp_ajax_up_rig_set_random_thumbnails', [$this, 'ajax_set_random_thumbnails']);
        add_action('wp_ajax_up_rig_delete_random_images', [$this, 'ajax_delete_random_images']);
        add_action('init', [$this, 'register_image_category']);
    }
    
    /**
     * Enregistre une taxonomie pour catégoriser les images random
     */
    public function register_image_category() {
        register_taxonomy('up_rig_category', 'attachment', [
            'labels' => [
                'name' => __('Catégories Random Images', 'up-random-image-generator'),
                'singular_name' => __('Catégorie Random Image', 'up-random-image-generator'),
            ],
            'public' => true,
            'show_ui' => true,
            'show_in_menu' => true,
            'show_admin_column' => true,
            'hierarchical' => true,
            'show_in_rest' => true,
        ]);
    }

    /**
     * Récupère ou crée le terme "Random Images"
     */
    private function get_or_create_random_term() {
        $term = get_term_by('slug', 'random-images', 'up_rig_category');
        if (!$term) {
            $result = wp_insert_term('Random Images', 'up_rig_category', ['slug' => 'random-images']);
            if (!is_wp_error($result)) {
                $term = get_term($result['term_id'], 'up_rig_category');
            }
        }
        return $term;
    }

    /**
     * Enregistre l'endpoint personnalisé
     */
    public function register_endpoint() {
        add_rewrite_rule(
            '^random-image/?([0-9]+)?/?([0-9]+)?/?$',
            'index.php?random_image=1&img_width=$matches[1]&img_height=$matches[2]',
            'top'
        );
        add_rewrite_tag('%random_image%', '([^&]+)');
        add_rewrite_tag('%img_width%', '([0-9]+)');
        add_rewrite_tag('%img_height%', '([0-9]+)');
    }
    
    /**
     * Gère les requêtes pour les images aléatoires
     */
    public function handle_request() {
        if (get_query_var('random_image')) {
            $width = get_query_var('img_width') ?: 800;
            $height = get_query_var('img_height') ?: 600;
            
            $this->serve_random_image($width, $height);
            exit;
        }
    }
    
    /**
     * Sert une image aléatoire
     */
    private function serve_random_image($width, $height) {
        $images = $this->get_all_images();
        
        if (empty($images)) {
            $this->serve_placeholder($width, $height);
            return;
        }
        
        // Sélectionner une image aléatoire
        $random_image = $images[array_rand($images)];
        $dir = $this->get_option_images_dir();
        $image_path = trailingslashit($dir) . $random_image;
        
        // Redimensionner si nécessaire
        $resized_image = $this->resize_image($image_path, $width, $height);
        
        if ($resized_image) {
            $this->output_image($resized_image);
        } else {
            $this->serve_placeholder($width, $height);
        }
    }
    
    /**
     * Récupère toutes les images du dossier
     */
    private function get_all_images() {
        $allowed_types = array('jpg', 'jpeg', 'png', 'gif', 'webp');
        $images = array();
        $dir = $this->get_option_images_dir();
        
        if (is_dir($dir)) {
            $files = scandir($dir);
            foreach ($files as $file) {
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                if (in_array($ext, $allowed_types)) {
                    $images[] = $file;
                }
            }
        }
        
        return $images;
    }
    
    /**
     * Redimensionne une image
     */
    private function resize_image($image_path, $width, $height) {
        $image_info = getimagesize($image_path);
        if (!$image_info) {
            return false;
        }
        
        $mime = $image_info['mime'];
        
        // Créer l'image source
        switch ($mime) {
            case 'image/jpeg':
                $src = imagecreatefromjpeg($image_path);
                break;
            case 'image/png':
                $src = imagecreatefrompng($image_path);
                break;
            case 'image/gif':
                $src = imagecreatefromgif($image_path);
                break;
            default:
                return false;
        }
        
        if (!$src) {
            return false;
        }
        
        // Créer l'image redimensionnée
        $dst = imagecreatetruecolor($width, $height);
        
        // Préserver la transparence pour PNG et GIF
        if ($mime == 'image/png' || $mime == 'image/gif') {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
            imagefilledrectangle($dst, 0, 0, $width, $height, $transparent);
        }
        
        imagecopyresampled(
            $dst, $src, 
            0, 0, 0, 0, 
            $width, $height, 
            imagesx($src), imagesy($src)
        );
        
        imagedestroy($src);
        
        return array('image' => $dst, 'mime' => $mime);
    }
    
    /**
     * Envoie l'image au navigateur
     */
    private function output_image($image_data) {
        header('Content-Type: ' . $image_data['mime']);
        header('Cache-Control: public, max-age=3600');
        
        switch ($image_data['mime']) {
            case 'image/jpeg':
                imagejpeg($image_data['image'], null, 90);
                break;
            case 'image/png':
                imagepng($image_data['image']);
                break;
            case 'image/gif':
                imagegif($image_data['image']);
                break;
        }
        
        imagedestroy($image_data['image']);
    }
    
    /**
     * Sert une image placeholder
     */
    private function serve_placeholder($width, $height) {
        $img = imagecreatetruecolor($width, $height);
        $bg_color = imagecolorallocate($img, 200, 200, 200);
        $text_color = imagecolorallocate($img, 100, 100, 100);
        
        imagefilledrectangle($img, 0, 0, $width, $height, $bg_color);
        
        $text = $width . ' x ' . $height;
        $font_size = 5;
        $text_width = imagefontwidth($font_size) * strlen($text);
        $text_height = imagefontheight($font_size);
        
        imagestring(
            $img, $font_size,
            ($width - $text_width) / 2,
            ($height - $text_height) / 2,
            $text, $text_color
        );
        
        header('Content-Type: image/png');
        imagepng($img);
        imagedestroy($img);
    }
    
    /**
     * Shortcode pour afficher une image aléatoire
     */
    public function shortcode_handler($atts) {
        $atts = shortcode_atts(array(
            'width' => 800,
            'height' => 600,
            'class' => '',
            'alt' => 'Image aléatoire'
        ), $atts);
        
        $url = home_url('random-image/' . $atts['width'] . '/' . $atts['height']);
        
        return sprintf(
            '<img src="%s" width="%d" height="%d" class="%s" alt="%s" />',
            esc_url($url),
            intval($atts['width']),
            intval($atts['height']),
            esc_attr($atts['class']),
            esc_attr($atts['alt'])
        );
    }
    
    /**
     * Ajoute le menu d'administration
     */
    public function add_admin_menu() {
        add_menu_page(
            'Random Images',
            'Random Images',
            'manage_options',
            'random-images',
            array($this, 'admin_page'),
            'dashicons-format-image',
            30
        );
    }
    
    /**
     * Page d'administration
     */
    public function admin_page() {
        $images = $this->get_all_images();
        $options = $this->get_options();
        $current_dir = $this->get_option_images_dir();
        ?>
        <div class="wrap">
            <h1>Random Image Generator</h1>
            <form method="post" action="options.php" class="card" style="margin-bottom:16px;">
                <?php
                settings_fields('up_rig_settings_group');
                do_settings_sections('up_rig_settings_page');
                submit_button();
                ?>
            </form>
            <div class="card">
                <h2><?php esc_html_e('Statut du dossier', 'up-random-image-generator'); ?></h2>
                <p><strong><?php esc_html_e('Dossier actuel :', 'up-random-image-generator'); ?></strong> <code><?php echo esc_html($current_dir); ?></code></p>
                <p><strong><?php esc_html_e('Images détectées :', 'up-random-image-generator'); ?></strong> <?php echo intval(count($images)); ?></p>
            </div>
            
            <div class="card">
                <h2>Utilisation</h2>
                <p>Vous pouvez utiliser ce plugin de plusieurs façons :</p>
                
                <h3>1. URL directe</h3>
                <code><?php echo home_url('random-image/800/600'); ?></code>
                <p>Format : <code>/random-image/[largeur]/[hauteur]</code></p>
                
                <h3>2. Shortcode</h3>
                <code>[random_image width="800" height="600" class="my-class" alt="Mon image"]</code>
                
                <h3>3. Dans votre thème PHP</h3>
                <code>&lt;img src="&lt;?php echo home_url('random-image/800/600'); ?&gt;" /&gt;</code>
            </div>
            
            <div class="card">
                <h2>Images disponibles (<?php echo count($images); ?>)</h2>
                <p>Dossier : <code><?php echo esc_html($current_dir); ?></code></p>
                <?php if (empty($images)): ?>
                    <p style="color: orange;">
                        <strong>Aucune image trouvée.</strong>
                    </p>
                <?php else: ?>
                    <ul>
                        <?php foreach (array_slice($images, 0, 50) as $img): ?>
                            <li><code><?php echo esc_html($img); ?></code></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <?php
            // Build CPT choices that support thumbnails
            $cpts = get_post_types(['show_ui' => true], 'objects');
            $cpt_options = [];
            if (is_array($cpts)) {
                foreach ($cpts as $slug => $obj) {
                    if (is_object($obj) && post_type_supports($slug, 'thumbnail')) {
                        $label = '';
                        if (isset($obj->labels) && isset($obj->labels->singular_name)) {
                            $label = $obj->labels->singular_name;
                        } elseif (isset($obj->label)) {
                            $label = $obj->label;
                        } else {
                            $label = ucfirst($slug);
                        }
                        $cpt_options[$slug] = $label;
                    }
                }
            }
            $nonce = wp_create_nonce('up_rig_nonce');
            ?>

            <div class="card" style="margin-top:16px;">
                <h2><?php esc_html_e('Maintenance: supprimer toutes les vignettes d\'un CPT', 'up-random-image-generator'); ?></h2>
                <p><?php esc_html_e('Choisissez un type de contenu et supprimez toutes ses images mises en avant.', 'up-random-image-generator'); ?></p>
                <div style="display:flex; gap:8px; align-items:center;">
                    <select id="up-rig-cpt" class="regular-text">
                        <?php foreach ($cpt_options as $slug => $label): ?>
                            <option value="<?php echo esc_attr($slug); ?>"><?php echo esc_html($label . ' (' . $slug . ')'); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button id="up-rig-clear-btn" class="button button-secondary"><?php esc_html_e('Supprimer toutes les vignettes', 'up-random-image-generator'); ?></button>
                    <span id="up-rig-clear-result" style="margin-left:8px;"></span>
                </div>
            </div>

            <div class="card" style="margin-top:16px;">
                <h2><?php esc_html_e('Maintenance: assigner des vignettes aléatoires à un CPT', 'up-random-image-generator'); ?></h2>
                <p><?php esc_html_e('Choisissez un type de contenu et assignez une image aléatoire comme vignette à chaque publication.', 'up-random-image-generator'); ?></p>
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <select id="up-rig-cpt-set" class="regular-text">
                        <?php foreach ($cpt_options as $slug => $label): ?>
                            <option value="<?php echo esc_attr($slug); ?>"><?php echo esc_html($label . ' (' . $slug . ')'); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label style="display:flex; align-items:center; gap:6px;">
                        <input type="checkbox" id="up-rig-overwrite" value="1" /> <?php esc_html_e('Remplacer les vignettes existantes', 'up-random-image-generator'); ?>
                    </label>
                    <button id="up-rig-set-btn" class="button button-primary"><?php esc_html_e('Assigner des vignettes aléatoires', 'up-random-image-generator'); ?></button>
                    <span id="up-rig-set-result" style="margin-left:8px;"></span>
                </div>
                <p style="margin-top:8px;"><small><?php esc_html_e('Source des images: dossier défini dans les paramètres du plugin.', 'up-random-image-generator'); ?></small></p>
            </div>

            <div class="card" style="margin-top:16px; border-left:4px solid #dc3232;">
                <h2><?php esc_html_e('Maintenance: supprimer les images random de la bibliothèque', 'up-random-image-generator'); ?></h2>
                <p><?php esc_html_e('Supprime définitivement toutes les images de la bibliothèque qui ont été importées par ce plugin (catégorie "Random Images").', 'up-random-image-generator'); ?></p>
                <p style="color:#dc3232;"><strong><?php esc_html_e('⚠️ Attention: cette action est irréversible !', 'up-random-image-generator'); ?></strong></p>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button id="up-rig-delete-btn" class="button button-secondary" style="border-color:#dc3232;color:#dc3232;"><?php esc_html_e('Supprimer toutes les images random', 'up-random-image-generator'); ?></button>
                    <span id="up-rig-delete-result" style="margin-left:8px;"></span>
                </div>
            </div>

            <script type="text/javascript">
            (function($){
                $('#up-rig-clear-btn').on('click', function(e){
                    e.preventDefault();
                    var pt = $('#up-rig-cpt').val();
                    if(!pt) return;
                    if(!confirm('<?php echo esc_js(__('Confirmez-vous la suppression de toutes les vignettes pour ce type ?', 'up-random-image-generator')); ?>')) return;
                    var $btn = $(this), $out = $('#up-rig-clear-result');
                    $btn.prop('disabled', true);
                    $out.text('<?php echo esc_js(__('Traitement en cours...', 'up-random-image-generator')); ?>');
                    $.post(ajaxurl, {
                        action: 'up_rig_clear_thumbnails',
                        nonce: '<?php echo esc_js($nonce); ?>',
                        post_type: pt
                    }).done(function(resp){
                        if(resp && resp.success){
                            $out.text(resp.data && resp.data.message ? resp.data.message : '<?php echo esc_js(__('Terminé.', 'up-random-image-generator')); ?>');
                        } else {
                            var msg = (resp && resp.data && resp.data.message) ? resp.data.message : '<?php echo esc_js(__('Erreur inconnue.', 'up-random-image-generator')); ?>';
                            $out.text(msg);
                        }
                    }).fail(function(){
                        $out.text('<?php echo esc_js(__('Erreur réseau.', 'up-random-image-generator')); ?>');
                    }).always(function(){
                        $btn.prop('disabled', false);
                    });
                });

                $('#up-rig-set-btn').on('click', function(e){
                    e.preventDefault();
                    var pt = $('#up-rig-cpt-set').val();
                    var overwrite = $('#up-rig-overwrite').is(':checked') ? 1 : 0;
                    if(!pt) return;
                    var $btn = $(this), $out = $('#up-rig-set-result');
                    $btn.prop('disabled', true);
                    $out.text('<?php echo esc_js(__('Traitement en cours...', 'up-random-image-generator')); ?>');
                    $.post(ajaxurl, {
                        action: 'up_rig_set_random_thumbnails',
                        nonce: '<?php echo esc_js($nonce); ?>',
                        post_type: pt,
                        overwrite: overwrite
                    }).done(function(resp){
                        if(resp && resp.success){
                            $out.text(resp.data && resp.data.message ? resp.data.message : '<?php echo esc_js(__('Terminé.', 'up-random-image-generator')); ?>');
                        } else {
                            var msg = (resp && resp.data && resp.data.message) ? resp.data.message : '<?php echo esc_js(__('Erreur inconnue.', 'up-random-image-generator')); ?>';
                            $out.text(msg);
                        }
                    }).fail(function(){
                        $out.text('<?php echo esc_js(__('Erreur réseau.', 'up-random-image-generator')); ?>');
                    }).always(function(){
                        $btn.prop('disabled', false);
                    });
                });

                $('#up-rig-delete-btn').on('click', function(e){
                    e.preventDefault();
                    if(!confirm('<?php echo esc_js(__('ATTENTION: Vous allez supprimer définitivement TOUTES les images random de la bibliothèque. Cette action est IRRÉVERSIBLE. Confirmez-vous ?', 'up-random-image-generator')); ?>')) return;
                    var $btn = $(this), $out = $('#up-rig-delete-result');
                    $btn.prop('disabled', true);
                    $out.text('<?php echo esc_js(__('Suppression en cours...', 'up-random-image-generator')); ?>');
                    $.post(ajaxurl, {
                        action: 'up_rig_delete_random_images',
                        nonce: '<?php echo esc_js($nonce); ?>'
                    }).done(function(resp){
                        if(resp && resp.success){
                            $out.text(resp.data && resp.data.message ? resp.data.message : '<?php echo esc_js(__('Terminé.', 'up-random-image-generator')); ?>');
                        } else {
                            var msg = (resp && resp.data && resp.data.message) ? resp.data.message : '<?php echo esc_js(__('Erreur inconnue.', 'up-random-image-generator')); ?>';
                            $out.text(msg);
                        }
                    }).fail(function(){
                        $out.text('<?php echo esc_js(__('Erreur réseau.', 'up-random-image-generator')); ?>');
                    }).always(function(){
                        $btn.prop('disabled', false);
                    });
                });
            })(jQuery);
            </script>
        </div>
        <?php
    }

    /**
     * AJAX: Supprimer toutes les vignettes (featured images) d'un CPT donné
     */
    public function ajax_clear_thumbnails() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission refusée.', 'up-random-image-generator')], 403);
        }
        check_ajax_referer('up_rig_nonce', 'nonce');

        $post_type = isset($_POST['post_type']) ? sanitize_key(wp_unslash($_POST['post_type'])) : '';
        if (!$post_type) {
            wp_send_json_error(['message' => __('Type de contenu invalide.', 'up-random-image-generator')], 400);
        }
        $pt_obj = get_post_type_object($post_type);
        if (!$pt_obj || !post_type_supports($post_type, 'thumbnail')) {
            wp_send_json_error(['message' => __('Ce type ne supporte pas les vignettes.', 'up-random-image-generator')], 400);
        }

        $args = [
            'post_type' => $post_type,
            'post_status' => 'any',
            'fields' => 'ids',
            'posts_per_page' => -1,
            'no_found_rows' => true,
        ];
        $ids = get_posts($args);
        $processed = 0;
        $changed = 0;
        foreach ($ids as $pid) {
            $processed++;
            if (has_post_thumbnail($pid)) {
                delete_post_thumbnail($pid);
                $changed++;
            }
        }
        wp_send_json_success([
            'processed' => $processed,
            'cleared' => $changed,
            'message' => sprintf(__('Vignettes supprimées: %d / %d', 'up-random-image-generator'), $changed, $processed),
        ]);
    }

    /**
     * AJAX: Supprimer toutes les images random de la bibliothèque
     */
    public function ajax_delete_random_images() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission refusée.', 'up-random-image-generator')], 403);
        }
        check_ajax_referer('up_rig_nonce', 'nonce');

        $term = $this->get_or_create_random_term();
        if (!$term || is_wp_error($term)) {
            wp_send_json_error(['message' => __('Impossible de trouver la catégorie Random Images.', 'up-random-image-generator')], 400);
        }

        // Récupérer toutes les images avec cette catégorie
        $args = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'tax_query' => [
                [
                    'taxonomy' => 'up_rig_category',
                    'field' => 'term_id',
                    'terms' => $term->term_id,
                ],
            ],
        ];
        $attachment_ids = get_posts($args);
        
        $deleted = 0;
        $failed = 0;
        
        foreach ($attachment_ids as $attach_id) {
            $result = wp_delete_attachment($attach_id, true); // true = force delete (bypass trash)
            if ($result) {
                $deleted++;
            } else {
                $failed++;
            }
        }

        wp_send_json_success([
            'deleted' => $deleted,
            'failed' => $failed,
            'total' => count($attachment_ids),
            'message' => sprintf(__('Images supprimées: %d, échecs: %d, total: %d', 'up-random-image-generator'), $deleted, $failed, count($attachment_ids)),
        ]);
    }

    /**
     * AJAX: Assigner des vignettes aléatoires à tous les posts d'un CPT
     * Paramètres: post_type (string), overwrite (0|1)
     */
    public function ajax_set_random_thumbnails() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission refusée.', 'up-random-image-generator')], 403);
        }
        check_ajax_referer('up_rig_nonce', 'nonce');

        $post_type = isset($_POST['post_type']) ? sanitize_key(wp_unslash($_POST['post_type'])) : '';
        $overwrite = isset($_POST['overwrite']) ? (int) $_POST['overwrite'] : 0;
        if (!$post_type) {
            wp_send_json_error(['message' => __('Type de contenu invalide.', 'up-random-image-generator')], 400);
        }
        if (!post_type_supports($post_type, 'thumbnail')) {
            wp_send_json_error(['message' => __('Ce type ne supporte pas les vignettes.', 'up-random-image-generator')], 400);
        }

        // Source images
        $dir = $this->get_option_images_dir();
        $images = $this->find_images_in_dir($dir);
        if (empty($images)) {
            wp_send_json_error(['message' => __('Aucune image disponible dans le dossier configuré.', 'up-random-image-generator')], 400);
        }

        // Collect posts
        $ids = get_posts([
            'post_type' => $post_type,
            'post_status' => 'any',
            'fields' => 'ids',
            'posts_per_page' => -1,
            'no_found_rows' => true,
        ]);

        $processed = 0;
        $updated = 0;
        $skipped = 0;
        
        // Mélanger les images pour une distribution équitable
        shuffle($images);
        $image_count = count($images);
        $image_index = 0;

        foreach ($ids as $pid) {
            $processed++;
            if (!$overwrite && has_post_thumbnail($pid)) {
                $skipped++;
                continue;
            }
            
            // Distribution cyclique: si on a assez d'images, chaque post reçoit une image différente
            // Sinon on boucle sur les images disponibles
            $selected_image = $images[$image_index % $image_count];
            $image_index++;
            
            $attachment_id = $this->import_local_image_to_media($selected_image, $pid);
            if ($attachment_id && !is_wp_error($attachment_id)) {
                set_post_thumbnail($pid, $attachment_id);
                $updated++;
            }
        }

        wp_send_json_success([
            'processed' => $processed,
            'updated' => $updated,
            'skipped' => $skipped,
            'message' => sprintf(__('Vignettes assignées: %d, ignorées: %d, total: %d', 'up-random-image-generator'), $updated, $skipped, $processed),
        ]);
    }

    // ===== Settings & helpers =====
    public function register_settings() {
        register_setting(
            'up_rig_settings_group',
            self::OPTION_KEY,
            [
                'type' => 'array',
                'sanitize_callback' => [$this, 'sanitize_options'],
                'default' => $this->get_default_options(),
            ]
        );

        add_settings_section(
            'up_rig_main_section',
            __('Paramètres', 'up-random-image-generator'),
            function () {
                echo '<p>' . esc_html__('Choisissez le dossier source et activez l\'assignation auto de l\'image mise en avant.', 'up-random-image-generator') . '</p>';
            },
            'up_rig_settings_page'
        );

        add_settings_field(
            'images_dir',
            __('Dossier d\'images', 'up-random-image-generator'),
            [$this, 'field_images_dir'],
            'up_rig_settings_page',
            'up_rig_main_section'
        );

        add_settings_field(
            'auto_set_featured',
            __('Définir une image mise en avant aléatoire si absente', 'up-random-image-generator'),
            [$this, 'field_auto_set_featured'],
            'up_rig_settings_page',
            'up_rig_main_section'
        );
    }

    private function get_default_options(): array {
        return [
            'images_dir' => trailingslashit($this->images_dir),
            'auto_set_featured' => false,
        ];
    }

    private function get_options(): array {
        $opts = get_option(self::OPTION_KEY, []);
        if (!is_array($opts)) $opts = [];
        return wp_parse_args($opts, $this->get_default_options());
    }

    private function get_option_images_dir(): string {
        $opts = $this->get_options();
        $dir = $opts['images_dir'] ?? $this->images_dir;
        return trailingslashit(wp_normalize_path($dir));
    }

    public function sanitize_options($input): array {
        $out = $this->get_default_options();
        if (is_array($input)) {
            if (!empty($input['images_dir']) && is_string($input['images_dir'])) {
                $dir = trim($input['images_dir']);
                if ($dir && $dir[0] !== '/' && strpos($dir, ':') === false) {
                    $dir = trailingslashit(ABSPATH . ltrim($dir, '/'));
                }
                $out['images_dir'] = trailingslashit(wp_normalize_path($dir));
            }
            $out['auto_set_featured'] = !empty($input['auto_set_featured']);
        }
        return $out;
    }

    public function field_images_dir() {
        $val = $this->get_option_images_dir();
        $exists = is_dir($val);
        echo '<input type="text" name="' . esc_attr(self::OPTION_KEY) . '[images_dir]" value="' . esc_attr($val) . '" class="regular-text" />';
        echo '<p class="description">' . esc_html__('Chemin absolu (ou relatif au dossier WordPress) vers un dossier contenant des images (jpg, jpeg, png, gif, webp).', 'up-random-image-generator') . '</p>';
        if ($exists) {
            echo '<p><span style="color:green">' . esc_html__('Dossier trouvé.', 'up-random-image-generator') . '</span></p>';
        } else {
            echo '<p><span style="color:#cc0000">' . esc_html__('Dossier introuvable. Dossier par défaut du plugin : ', 'up-random-image-generator') . '</span><code>' . esc_html($this->images_dir) . '</code></p>';
        }
    }

    public function field_auto_set_featured() {
        $opts = $this->get_options();
        $checked = !empty($opts['auto_set_featured']);
        echo '<label><input type="checkbox" name="' . esc_attr(self::OPTION_KEY) . '[auto_set_featured]" value="1" ' . checked($checked, true, false) . ' /> ' . esc_html__('Activer', 'up-random-image-generator') . '</label>';
    }

    // ===== Featured image auto-set =====
    public function maybe_set_random_featured_image($post_ID, $post, $update) {
        if (wp_is_post_revision($post_ID)) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!in_array($post->post_status, ['publish','future','draft','pending'], true)) return;
        if (!post_type_supports($post->post_type, 'thumbnail')) return;

        $opts = $this->get_options();
        if (empty($opts['auto_set_featured'])) return;
        if (has_post_thumbnail($post_ID)) return;

        $dir = $this->get_option_images_dir();
        $images = $this->find_images_in_dir($dir);
        if (empty($images)) return;

        $random = $images[array_rand($images)];
        $attachment_id = $this->import_local_image_to_media($random, $post_ID);
        if ($attachment_id && !is_wp_error($attachment_id)) {
            set_post_thumbnail($post_ID, $attachment_id);
        }
    }

    private function find_images_in_dir(string $dir): array {
        $dir = trailingslashit(wp_normalize_path($dir));
        if (!is_dir($dir)) return [];
        $patterns = ['*.jpg','*.jpeg','*.png','*.gif','*.webp'];
        $files = [];
        foreach ($patterns as $p) {
            $glob = glob($dir . $p, GLOB_NOSORT);
            if (is_array($glob)) $files = array_merge($files, $glob);
        }
        return array_values(array_filter(array_unique($files), 'is_file'));
    }

    /**
     * Cherche si une image avec ce chemin source existe déjà dans la bibliothèque
     */
    private function find_existing_attachment_by_source(string $filepath) {
        $normalized_path = wp_normalize_path($filepath);
        $args = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => [
                [
                    'key' => '_up_rig_source_path',
                    'value' => $normalized_path,
                    'compare' => '=',
                ],
            ],
        ];
        $existing = get_posts($args);
        return !empty($existing) ? $existing[0] : 0;
    }

    private function import_local_image_to_media(string $filepath, int $post_id = 0) {
        if (!file_exists($filepath)) return 0;
        
        // Vérifier si l'image existe déjà (éviter les doublons)
        $existing_id = $this->find_existing_attachment_by_source($filepath);
        if ($existing_id) {
            return $existing_id;
        }
        
        $filename = wp_basename($filepath);
        $filetype = wp_check_filetype($filename, null);
        if (empty($filetype['type'])) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $mime_map = [
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'png' => 'image/png',
                'gif' => 'image/gif',
                'webp' => 'image/webp',
            ];
            $filetype['type'] = $mime_map[$ext] ?? 'image/jpeg';
        }
        $contents = @file_get_contents($filepath);
        if ($contents === false) return 0;
        $upload = wp_upload_bits($filename, null, $contents);
        if (!empty($upload['error'])) return 0;
        $attachment = [
            'guid' => $upload['url'],
            'post_mime_type' => $filetype['type'],
            'post_title' => sanitize_file_name(pathinfo($filename, PATHINFO_FILENAME)),
            'post_content' => '',
            'post_status' => 'inherit',
        ];
        $attach_id = wp_insert_attachment($attachment, $upload['file'], $post_id);
        if (is_wp_error($attach_id) || !$attach_id) return 0;
        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        $attach_data = wp_generate_attachment_metadata($attach_id, $upload['file']);
        wp_update_attachment_metadata($attach_id, $attach_data);
        
        // Stocker le chemin source pour éviter les doublons futurs
        update_post_meta($attach_id, '_up_rig_source_path', wp_normalize_path($filepath));
        
        // Assigner la catégorie "Random Images"
        $term = $this->get_or_create_random_term();
        if ($term && !is_wp_error($term)) {
            wp_set_object_terms($attach_id, (int) $term->term_id, 'up_rig_category', false);
        }
        
        return $attach_id;
    }
}

// Initialiser le plugin
new Random_Image_Generator();

// Activer les permalinks lors de l'activation du plugin
register_activation_hook(__FILE__, function() {
    flush_rewrite_rules();
});

// Nettoyer lors de la désactivation
register_deactivation_hook(__FILE__, function() {
    flush_rewrite_rules();
});