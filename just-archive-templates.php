<?php

defined('ABSPATH') or die('No script kiddies please');

/*
Plugin Name: Just Archive Templates
Plugin URI: https://github.com/toolstack/just-archive-templates
Description: WordPress plugin to display an archive by category, tag or custom query.
Version: 1.7.7
Author: GregRoss
Author URI: https://toolstack.com
License: MIT

Copyright (c) 2017 by Eric Teubert

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in
all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
THE SOFTWARE.
*/

/*
 * internal version number
 * Used to determine whether plugin has been updated
 */
define('JUST_ARCHIVE_TEMPLATES_VERSION', '20');

if (!class_exists('JustArchiveTemplates')) {
    if (function_exists('add_action') && function_exists('register_activation_hook')) {
        add_action('plugins_loaded', ['JustArchiveTemplates', 'get_object']);
        add_action('activate_just-archive-templates/just-archive-templates.php', ['JustArchiveTemplates', 'activation_hook']);
    }

    class JustArchiveTemplates
    {
        // current template settings
        public static $settings;

        private static $classobj;
        private $shortcode_attributes;
        private $pagination;
        private $controls;

        // Constants
        private static $CSS_DEFAULT = "
.just_archive_templates_wrapper .permalink {
	font-weight: bold;
}

.just_archive_templates_wrapper td {
	vertical-align: top;
}

.just_archive_templates_wrapper img {
	padding: 5px
}
";

        private static $TEMPLATE_DEFAULT = "
<tr>
	<td>%POST_THUMBNAIL|50x50%</td>
	<td>
		<a href=\"%PERMALINK%\" class=\"permalink\">%TITLE%</a> <br/>
		<em>%DATE%</em> by <em>%AUTHOR%</em> <br/>
		Filed as: %CATEGORIES|, %
	</td>
</tr>
";

        private static $TEMPLATE_BEFORE_DEFAULT = "
<table>
	<thead>
		<tr>
			<th>Thumb</th>
			<th>Title</th>
		</tr>
	</thead>
	<tbody>
";

        private static $TEMPLATE_AFTER_DEFAULT = "
	</tbody>
</table>
";

        private static $THUMB_DEFAULT = '';


        public function __construct()
        {
            $this->load_textdomain();
            add_shortcode('ArchiveTemplate', [$this, 'shortcode']);
            add_action('admin_menu', [$this, 'add_menu_entry']);
            add_action('admin_enqueue_scripts', [$this, 'load_scripts']);

            add_action('wp_ajax_just_archive_templates_paginate', [$this, 'ajax_page']);
            add_action('wp_ajax_nopriv_just_archive_templates_paginate', [$this, 'ajax_page']);

            add_action('wp_enqueue_scripts', function () {
                wp_register_script('just-archive-templates-pagination', plugins_url('js/just-archive-templates.js', __FILE__), ['jquery'], JUST_ARCHIVE_TEMPLATES_VERSION, array('in_footer' => true));

                wp_localize_script('just-archive-templates-pagination', 'just_archive_templates', [
                    'ajaxurl' => admin_url('admin-ajax.php'),
                ]);
            });

            // only run update hooks if the plugin is already active
            $active_plugins = get_option('active_plugins');
            if (in_array('just-archive-templates/just-archive-templates.php', $active_plugins)) {
                $this->keep_backwards_compatibility();
            }
        }

        public function load_scripts()
        {
            if (filter_input(INPUT_GET, 'page') === 'just_archive_templates_options_handle') {
                wp_enqueue_script('just-archive-templates-ace', plugins_url('vendor/ace/ace.js', __FILE__), null, JUST_ARCHIVE_TEMPLATES_VERSION, array('in_footer' => true));
                wp_enqueue_script('just-archive-templates-admin', plugins_url('js/just-archive-templates-admin.js', __FILE__), null, JUST_ARCHIVE_TEMPLATES_VERSION, array('in_footer' => true));
                wp_enqueue_style('just-archive-template-theme', plugins_url('css/just-archive-templates-admin.css', __FILE__), null, JUST_ARCHIVE_TEMPLATES_VERSION);
            }
        }

        public static function activation_hook()
        {
            global $wp_version;

            // Load Text-Domain
            $obj = JustArchiveTemplates::get_object();
            $obj->load_textdomain();

            // check wp version
            if (!version_compare($wp_version, '3.0', '>=')) {
                deactivate_plugins(__FILE__);
                wp_die(esc_html(wp_sprintf('%s: '.__('Sorry, This plugin requires WordPress 3.0+', 'just-archive-templates'), self::get_plugin_data('Name'))));
            }

            // set default template name
            add_option('just_archive_templates_default_template_name', 'default');
            // create default template
            $obj->create_default_template();
        }

        public static function get_default_template_name()
        {
            $name = get_option('just_archive_templates_default_template_name');

            return (strlen($name) > 0) ? $name : 'default';
        }

        public function create_default_template()
        {
            $default_name = self::get_default_template_name();
            $settings = $this->get_template_options();
            if (!array_key_exists($default_name, $settings)) {
                // TODO: refactor model just_archive_templates_settings::new
                // TODO: refactor model just_archive_templates_settings::new_with_defaults
                $settings[$default_name] = [
                    'name' => $default_name,
                    'css' => JustArchiveTemplates::$CSS_DEFAULT,
                    'default_thumb' => JustArchiveTemplates::$THUMB_DEFAULT,
                    'template' => JustArchiveTemplates::$TEMPLATE_DEFAULT,
                    'template_after' => JustArchiveTemplates::$TEMPLATE_AFTER_DEFAULT,
                    'template_before' => JustArchiveTemplates::$TEMPLATE_BEFORE_DEFAULT,
                ];
                update_option('just_archive_templates', $settings);
            }
        }

        public function ajax_page()
        {
            $shortcode_attributes = array_key_exists('shortcode_attributes', $_GET) ? wp_unslash($_GET['shortcode_attributes']) : null;

            if (is_null($shortcode_attributes) || empty($shortcode_attributes) || wp_verify_nonce($shortcode_attributes['wp_nonce'])) {
                exit;
            }

            echo $this->shortcode($shortcode_attributes);

            exit;
        }

        public function shortcode($atts)
        {
            $this->shortcode_attributes = shortcode_atts([
                'query' => '',
                'category' => '',
                'tag' => '',
                'template' => self::get_default_template_name(),
                'pagination' => false,
                'controls' => 'both', // controls for pagination: top / bottom / both
            ], $atts);

            extract($this->shortcode_attributes);

            $this->pagination = (int) $pagination;
            if ($this->pagination < 1) {
                $this->pagination = false;
            }

            $this->controls = $controls;

            if ($query !== '') {
                return $this->display_by_query($query, $template);
            }
            if ($category !== '') {
                return $this->display_by_category($category, $template);
            }

            return $this->display_by_tag($tag, $template);
        }

        public function add_menu_entry()
        {
            add_submenu_page('options-general.php', 'Just Archive Templates', 'Just Archive Templates', 'manage_options', 'just_archive_templates_options_handle', [$this, 'settings_page']);
        }

        public function render_element($post, $template)
        {
            require_once dirname(__FILE__).'/parser.php';
            $parser = new Just_Archive_Templates_Parser($post, $template);

            return $parser->render();
        }

        public function get_current_page_number()
        {
            if( array_key_exists('just_archive_templates_page', $_GET) ) {
                return (int) sanitize_text_field(wp_unslash($_GET['just_archive_templates_page']));
            }

            return 1;
        }

        public function add_pagination_parameters($parameters)
        {
            if (!$this->pagination) {
                return $parameters;
            }

            $parameters['posts_per_page'] = $this->pagination;
            $parameters['paged'] = $this->get_current_page_number();

            return $parameters;
        }

        public function set_post_status_parameters($parameters, $template)
        {
            // If the query already includes a post_status entry (aka the user has provided one in
            // the query argument of the shortcode) don't override it.
            if (array_key_exists('post_status', $parameters)) {
                return $parameters;
            }

            $parameters['post_status'] = apply_filters('just_archive_templates_post_status', ['publish'], $template);

            return $parameters;
        }

        public function display_by_category($category, $template = false)
        {
            $parameters = [
                'posts_per_page' => -1,
                'category_name' => $category,
            ];

            $parameters = $this->add_pagination_parameters($parameters);
            $parameters = $this->set_post_status_parameters($parameters, $template);

            return $this->display_by_query_parameters($parameters, $template);
        }

        public function display_by_tag($tag, $template = false)
        {
            $parameters = [
                'posts_per_page' => -1,
                'tag' => $tag,
            ];

            $parameters = $this->add_pagination_parameters($parameters);
            $parameters = $this->set_post_status_parameters($parameters, $template);

            return $this->display_by_query_parameters($parameters, $template);
        }

        public function display_by_query($query, $template = false)
        {
            // sometimes WordPress does stupid stuff with ampersands
            $query = str_replace('&amp;', '&', $query);
            $query = str_replace('#038;', '&', $query);
            $query = str_replace('&&', '&', $query);

            if (!stristr($query, 'posts_per_page')) {
                $query .= '&posts_per_page=-1';
            }

            // turn query string into parameter array
            parse_str($query, $parameters);

            $parameters = $this->add_pagination_parameters($parameters);
            $parameters = $this->set_post_status_parameters($parameters, $template);

            return $this->display_by_query_parameters($parameters, $template);
        }

        public function display_pagination_controls($loop)
        {
            global $wp;

            $total_items = (int) $loop->found_posts;
            $items_per_page = (int) $this->pagination;

            if (!$items_per_page || !$total_items) {
                return;
            }

            $total_pages = ceil($total_items / $items_per_page);
            $current_page = $this->get_current_page_number();

            $server_host = 'localhost';
            $server_uri = '/';

            if( array_key_exists('HTTP_HOST', $_SERVER)) {
                $server_host = sanitize_url( wp_unslash( $_SERVER['HTTP_HOST']));
            }

            if( array_key_exists( 'REQUEST_URI', $_SERVER)) {
                $server_uri = sanitize_url( wp_unslash( $_SERVER['REQUEST_URI']));
            }

            $current_url = 'http' . (array_key_exists('HTTPS', $_SERVER) ? 's' : '') . '://' . "{$server_host}/{$server_uri}";
            ?>
			<ul class="just-archive-templates-pagination">
			<?php for ($i = 1; $i <= $total_pages; ++$i) { ?>
				<li class="just-archive-templates-pagination-item">
					<?php if ($current_page === $i) { ?>
						<?php echo esc_html($i); ?>
					<?php } else { ?>
                        <?php wp_nonce_field('pagination', '_just_archive_templates_nonce'); ?>
						<a
							href="<?php echo esc_attr(add_query_arg('just_archive_templates_page', $i, $current_url)); ?>"
							class="just-archive-templates-pagination-link"
							data-page="<?php echo esc_attr($i); ?>">
							<?php echo esc_html($i); ?>
						</a>
					<?php } ?>
				</li>
			<?php } ?>
			</ul>
			<?php
        }

        public static function get_object()
        {
            if (null === self::$classobj) {
                self::$classobj = new self();
            }

            return self::$classobj;
        }

        public function load_textdomain()
        {
            $plugin_dir = basename(dirname(__FILE__));
            load_plugin_textdomain('just-archive-templates', false, $plugin_dir.'/languages');
        }

        private function settings_page_change_default_action() {
            $new_template_name = '';

            if( array_key_exists( 'choose_template_name', $_POST ) ) {
                $new_template_name = sanitize_text_field(wp_unslash($_POST['choose_template_name']));
            }
            $settings = $this->get_template_options();

            if( array_key_exists($new_template_name, $settings)) {
                update_option('just_archive_templates_default_template_name', $new_template_name);
                ?>
                    <div class="updated">
                        <p><?php
                        // Translators: 1: template name
                        echo esc_html(wp_sprintf(__('Template "%1s" is now your default. All [ArchiveTemplate ...] shortcodes without a template option will use this to display the archive.', 'just-archive-templates'), $new_template_name));
                        ?>
                        </p>
                    </div>
                <?php
            } else {
                ?>
                    <div class="error">
                        <p><?php
                        // Translators: 1: template name
                        echo esc_html(wp_sprintf(__('Template "%1s" not found!', 'just-archive-templates'), $new_template_name));
                        ?>
                        </p>
                    </div>
                <?php
            }
        }

        private function settings_page_delete_action( $settings, $current_template )
        {
            if( array_key_exists( $current_template, $settings ) )
            {
                unset($settings[$current_template]);
                update_option('just_archive_templates', $settings);
            }

            // if default template is deleted, make another one default
            if ($current_template == self::get_default_template_name() && count($settings) > 0) {
                $first_template_name = array_shift(array_keys($settings));
                update_option('just_archive_templates_default_template_name', $first_template_name);
            }

            ?>
                <div class="updated">
                    <p>
                        <?php
                        // Translators: 1: name of the template.
                        echo esc_html(wp_sprintf(__('Template "%1s" deleted.', 'just-archive-templates'), $current_template)); ?>
                    </p>
                </div>
            <?php

            return $settings;
        }

        private function settings_page_edit_action( $settings )
        {
            if( array_key_exists('just_archive_templates', $_POST )) {
                foreach ($_POST['just_archive_templates'] as $key => $value) {
                    $template_name_key = sanitize_text_entry(wp_unslash($key));
                    $template_name_value = sanitize_text_entry(wp_unslash($value['name']));
                    // update name
                    if ($template_name_key != $template_name_value) {
                        // remove old settings entry
                        unset($settings[$template_name_key]);
                        // update default_template_name setting
                        update_option('just_archive_templates_default_template_name', $template_name);
                    }

                    // update all options
                    $settings[$template_name] = $value;
                }
                update_option('just_archive_templates', $settings);
            }
            return $settings;
        }

        private function settings_page_create_action( $settings )
        {
            $new_template_name = '';
            if( isset($_POST) && array_key_exists('just_archive_templates_new_template_name', $_POST)) {
                $new_template_name = sanitize_text_field(wp_unslash($_POST['just_archive_templates_new_template_name']));
            }

            if (array_key_exists($new_template_name, $settings) || $new_template_name == '' ) {
                $success = false;
            } else {
                $settings[$new_template_name] = [
                    'name' => $new_template_name,
                    'css' => JustArchiveTemplates::$CSS_DEFAULT,
                    'default_thumb' => JustArchiveTemplates::$THUMB_DEFAULT,
                    'template' => JustArchiveTemplates::$TEMPLATE_DEFAULT,
                    'template_after' => JustArchiveTemplates::$TEMPLATE_AFTER_DEFAULT,
                    'template_before' => JustArchiveTemplates::$TEMPLATE_BEFORE_DEFAULT,
                ];

                update_option('just_archive_templates', $settings);

                // if it is the only template setting, that means the default has been deleted
                // so we make the newly created one the new default
                if (count($settings) === 1) {
                    update_option('just_archive_templates_default_template_name', $new_template_name);
                }

                $success = true;
            }

            if ($success) {
                $tab = 'edit'; // display edit-template-form for this template
                ?>
                    <div class="updated">
                        <p>
                            <?php
                            // Translators: 1: name of the template.
                            echo esc_html(wp_sprintf(__('Template "%1s" created.', 'just-archive-templates'), $new_template_name)); ?>
                        </p>
                    </div>
                <?php
            } else {
                $tab = 'add'; // display add-template-form again
                ?>
                    <div class="error">
                        <p>
                            <?php
                            // Translators: 1: name of the template.
                            echo esc_html(wp_sprintf(__('Template "%1s" already exists.', 'just-archive-templates'), $new_template_name)); ?>
                        </p>
                    </div>
                <?php
            }

            return $settings;
        }

        public function settings_page()
        {
            $tab = (isset($_REQUEST) && array_key_exists('tab', $_REQUEST) && $_REQUEST['tab'] == 'add') ? 'add' : 'edit';
            $current_template = $this->get_current_template_name();
            $settings = $this->get_template_options();
            $nonce = (isset($_REQUEST) && array_key_exists('_just_archive_templates_nonce', $_REQUEST)) ? sanitize_text_field(wp_unslash($_REQUEST['_just_archive_templates_nonce'])) : '';

            // CHANGE DEFAULT action
            if (array_key_exists('change_default', $_POST) && strlen(sanitize_text_field(wp_unslash($_POST['choose_template_name']))) > 0 && wp_verify_nonce($nonce, 'make_default')) {
                $this->settings_page_change_default_action();
            }
            // DELETE action
            elseif (array_key_exists('delete', $_POST) && strlen(sanitize_text_field(wp_unslash($_POST['delete']))) > 0 && wp_verify_nonce($nonce, 'edit')) {
                $settings = $this->settings_page_delete_action( $settings, $current_template );
            }
            // EDIT action
            elseif (array_key_exists('action', $_POST) && sanitize_text_field(wp_unslash($_POST['action'])) == 'edit' && wp_verify_nonce($nonce, 'edit')) {
                $settings = $this->settings_page_edit_action( $settings );
            }
            // CREATE action
            elseif (array_key_exists('just_archive_templates_new_template_name', $_POST) && wp_verify_nonce($nonce, 'create')) {
                 $settings = $this->settings_page_create_action( $settings );
            }

            // disable "edit" tab if there is nothing to show
            if (count($settings) === 0) {
                $tab = 'add';
            }

            ?>

			<div class="wrap">
				<div id="icon-options-general" class="icon32"></div>
				<h2 class="nav-tab-wrapper">
					<a href="<?php echo esc_html(admin_url('options-general.php?page=just_archive_templates_options_handle')); ?>" class="nav-tab <?php echo esc_attr(($tab == 'edit') ? 'nav-tab-active' : '');?>">
						<?php echo esc_html__('Edit Templates', 'just-archive-templates'); ?>
					</a>
					<a href="<?php echo esc_html(admin_url('options-general.php?page=just_archive_templates_options_handle&tab=add')); ?>" class="nav-tab <?php echo esc_attr(($tab == 'add') ? 'nav-tab-active' : ''); ?>">
						<?php echo esc_html__('Add Templates', 'just-archive-templates'); ?>
					</a>
				</h2>

				<div class="metabox-holder has-right-sidebar">
					<?php
                    $this->settings_page_sidebar();

            if ($tab == 'edit') {
                $this->settings_page_edit();
            } else {
                $this->settings_page_add();
            }
            ?>
				</div> <!-- .metabox-holder -->
			</div> <!-- .wrap -->
		<?php
        }

        private function do_plugin_update($old_version, $current_version)
        {
            // all updates before introduction of version number
            if (!$old_version) {
                $this->update_from_zero();
            }
            // if ( $old_version == 20 ) ...
            // if ( $old_version < 30 && $current_version == 40 ) ...
            // ...
        }

        private function update_from_zero()
        {
            // Placeholder for future updates.
        }

        private function get_template_options()
        {
            $settings = get_option('just_archive_templates');

            if (!is_array($settings)) {
                $settings = [];
            }

            return array_map('stripslashes_deep', $settings);
        }

        private function keep_backwards_compatibility()
        {
            if (!defined('JUST_ARCHIVE_TEMPLATES_VERSION')) {
                return;
            }

            $current_version = (int) JUST_ARCHIVE_TEMPLATES_VERSION;
            $old_version = (int) get_option(__CLASS__.'_version');

            // if versions are equal, there is nothing to do
            if ($current_version === $old_version) {
                return;
            }

            // do the updates based on old and current version
            $this->do_plugin_update($old_version, $current_version);

            // update internal version
            update_option(__CLASS__.'_version', $current_version);
        }

        private function display_by_query_parameters($parameters, $template)
        {
            $loop = new WP_Query($parameters);

            if (!$template) {
                $template = self::get_default_template_name();
            }

            return $this->display_by_loop($loop, $template);
        }

        private function display_by_loop($loop, $template = false)
        {
            global $post;

            $all_settings = $this->get_template_options();

            if (!$template) {
                $template = self::get_default_template_name();
            }

            $settings = $all_settings[$template];
            JustArchiveTemplates::$settings = $settings;

            if (!$settings) {
               // Translators: 1: name of the template.
               return '<div>' . wp_sprintf(__('Just Archive Templates Error: Unknown template "%1s"', 'just-archive-templates'), esc_attr($template)).'</div>';
            }

            wp_enqueue_style('just-archive-templates-frontend', plugins_url('css/just-archive-templates-frontend.css', __FILE__), null, JUST_ARCHIVE_TEMPLATES_VERSION);

            if ($this->pagination) {
                wp_enqueue_script('just-archive-templates-pagination');
            }

            ob_start();
            ?>
			<div class="just_archive_templates_wrapper">

				<?php if ($settings['css']) { ?>
					<style type="text/css" media="screen">
						<?php echo $settings['css']; ?>
					</style>
				<?php } ?>

				<?php if ($this->pagination && in_array($this->controls, ['top', 'both'])) { ?>
					<?php $this->display_pagination_controls($loop); ?>
				<?php } ?>

				<?php echo $settings['template_before']; ?>
				<?php while ($loop->have_posts()) { ?>
					<?php $loop->the_post(); ?>
					<?php echo $this->render_element($post, $settings['template']); ?>
				<?php } ?>
				<?php echo $settings['template_after']; ?>

				<?php if ($this->pagination && in_array($this->controls, ['bottom', 'both'])) { ?>
					<?php $this->display_pagination_controls($loop); ?>
				<?php } ?>

			</div>
			<script type="text/javascript">
			var just_archive_templates_shortcode_attributes = <?php echo json_encode($this->shortcode_attributes); ?>
			</script>
			<?php
            $content = ob_get_contents();
            ob_end_clean();

            wp_reset_postdata();

            // surrounding div is required for pagination JS replacement
            return '<div class="just-archive-templates-outer-wrapper">'.$content.'</div>';
        }

        private function get_plugin_data($value = 'Version')
        {
            $plugin_data = get_plugin_data(__FILE__);

            return $plugin_data[$value];
        }

        private function settings_page_sidebar()
        {
            ?>
				<!-- Sidebar -->
				<div class="inner-sidebar">

					<?php
                    $name = $this->get_current_template_name();
            if ($name == self::get_default_template_name()) {
                $template_part = ' ';
            } else {
                $template_part = ' template="'.$name.'" ';
            }
            ?>
					<div id="wp-just-archive-templates-usagebox" class="postbox">
						<h3><span><?php esc_html_e('Examples', 'just-archive-templates'); ?></span></h3>
						<div class="inside">
							<p>
								<?php echo esc_html__('Here are some example shortcodes. Copy them into any of your posts or pages and modify to your liking.', 'just-archive-templates'); ?>
							</p>
							<p>
								<input type="text" name="example1" class="large-text" value='[ArchiveTemplate<?php echo esc_attr($template_part); ?>category="kitten"]'>
								<?php echo esc_html__('Display all posts in the "kitten" category.', 'just-archive-templates'); ?>
							</p>
							<p>
								<input type="text" name="example2" class="large-text" value='[ArchiveTemplate<?php echo esc_attr($template_part); ?>tag="kitten"]'>
								<?php echo esc_html__('Display all posts tagged with "kitten".', 'just-archive-templates'); ?>
							</p>
							<p>
								<input type="text" name="example3" class="large-text" value='[ArchiveTemplate<?php echo esc_attr($template_part); ?>query="year=1984"]'>
								<?php
                                // Translators: 1: the opening a tag 2: the closing a tag.
                                echo wp_sprintf(__('Display all posts published in year 1984. See %1$sWordPress Codex%2$s for all options.', 'just-archive-templates'), '<a href="https://codex.wordpress.org/Class_Reference/WP_Query" target="_blank">', '</a>'); ?>
							</p>
						</div>
					</div>

					<div id="wp-just-archive-templates-placeholders" class="postbox">
						<h3><span><?php esc_html_e('Placeholders', 'just-archive-templates'); ?></span></h3>
						<div class="inside">
							<div class="inline-pre">
								<p>
								  	<pre>%TITLE%</pre><br/><?php echo esc_html__('The post title.', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%PERMALINK%</pre><br/><?php echo esc_html__('The post permalink.', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%AUTHOR%</pre><br/><?php echo esc_html__('The post author.', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%CATEGORIES%</pre><br/><?php echo esc_html__('The post categories as unordered list.', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%CATEGORIES|...%</pre><br/><?php echo __('The post categories with a custom separator. Example: <pre>%CATEGORIES|, %</pre>', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%TAGS%</pre><br/><?php echo esc_html__('The post tags with default separator.', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%TAGS|...%</pre><br/><?php echo __('The post tags with a custom separator. Example: <pre>%TAGS|, %</pre>', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%EXCERPT%</pre><br/><?php echo esc_html__('The post excerpt.', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%POST_META|...%</pre><br/><?php echo __('Any post meta. Example: <pre>%POST_META|duration%</pre>', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%POST_META|...|...%</pre><br/><?php echo __('Any post meta list, separated by custom HTML. Example: <pre>%POST_META|guest|&lt;br&gt;%</pre>', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%DATE%</pre><br/><?php echo esc_html__('The post date with default format.', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%DATE|...%</pre><br/><?php echo __('The post date with custom format. Example: <pre>%DATE|Y/m/d%</pre>', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%POST_THUMBNAIL|...x...%</pre><br/><?php echo __('The post thumbnail with certain dimensions. Example: <pre>%POST_THUMBNAIL|75x75%</pre>', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%COMMENTS%</pre><br/><?php echo esc_html__('The post comment count.', 'just-archive-templates'); ?> <br/><br/>
								  	<pre>%ACF|field_name%</pre><br/><?php
                                    // Translators: 1: a link to advancedcustomfields.com 2: a link to the get_field docs on advancedcustomfields.com
                                    echo sprintf(__('Display %1$s field. Uses the %2$s function.', 'just-archive-templates'),
                '<a href="https://www.advancedcustomfields.com" target="_blank">ACF</a>',
                '<a href="https://www.advancedcustomfields.com/resources/get_field/" target="_blank"><pre>get_field()</pre></a>'
            ); ?> <br/>
								</p>
							</div>

						</div>
					</div>

				</div> <!-- side-info-column -->
			<?php
        }

        private function settings_page_add()
        {
            ?>
				<!-- Main Column -->
				<div id="post-body">
					<div id="post-body-content">
						<div class="postbox">
							<h3><span><?php esc_html_e('Add Template', 'just-archive-templates'); ?></span></h3>

							<div class="inside">
								<form action="" method="post">
                                    <?php wp_nonce_field('create', '_just_archive_templates_nonce'); ?>

									<table class="form-table">
										<tbody>
											<tr>
												<th scope="row">
													<?php echo esc_html__('New Template Name', 'just-archive-templates'); ?>
												</th>
												<td>
													<input type="text" name="just_archive_templates_new_template_name" value="" id="just_archive_templates_new_template_name" class="large-text">
													<p>
														<small><?php echo esc_html__('This name will be used in the shortcode to identify the template.<br/>Example: If you name the template "rockstar", then you can use it with a shortcode like <em>[ArchiveTemplate template="rockstar" category="..."]</em>', 'just-archive-templates'); ?></small>
													</p>
												</td>
											</tr>
										</tbody>
									</table>

									<p class="submit">
										<input type="submit" class="button-primary" value="<?php esc_html_e('Add New Template', 'just-archive-templates'); ?>" />
									</p>

									<br class="clear" />

								</form>
							</div> <!-- .inside -->

						</div> <!-- #add_template -->
					</div> <!-- #post-body-content -->
				</div> <!-- #post-body -->
			<?php
        }

        private function get_current_template_name()
        {
            // check template chooser
            $name = (array_key_exists('choose_template_name', $_REQUEST)) ? sanitize_text_field(wp_unslash($_REQUEST['choose_template_name'])) : false;
            // check if a new template has been created
            $name = (!$name && isset($_POST) && array_key_exists('just_archive_templates_new_template_name', $_POST)) ? sanitize_text_field(wp_unslash($_POST['just_archive_templates_new_template_name'])) : $name;
            // fallback to 'default' template
            $name = (!$name) ? self::get_default_template_name() : $name;

            // check if template has been renamed
            if (isset($_POST) && array_key_exists('just_archive_templates', $_POST) && array_key_exists($name, $_POST['just_archive_templates']) && array_key_exists('name', $_POST['just_archive_templates'][$name]) && sanitize_text_field(wp_unslash($_POST['just_archive_templates'][$name]['name'])) != $name) {
                $name = sanitize_text_field(wp_unslash($_POST['just_archive_templates'][$name]['name']));
            }

            // does it still exist? might be deleted
            $all_settings = $settings = $this->get_template_options();
            if( array_key_exists( $name, $all_settings) ) {
                $settings = $all_settings[$name];
            } else {
                // if the setting does not exist, take the first you can get
                $name = array_keys($all_settings);
                $name = array_shift($name);
            }

            return $name;
        }

        private function settings_page_edit()
        {
            $name = $this->get_current_template_name();
            $field_name = 'just_archive_templates['.$name.']';

            $all_template_settings = $settings = $this->get_template_options();
            $settings = $all_template_settings[$name];
            $default_template = get_option('just_archive_templates_default_template_name');
            ?>
				<!-- Main Column -->
				<div id="post-body">
					<div id="post-body-content">

						<?php // only allow template switching when there is more than one?>
						<?php if (count($all_template_settings) > 1) { ?>
							<div id="switch_template" class="postbox">
								<h3><span><?php esc_html_e('Choose Template', 'just-archive-templates'); ?></span></h3>
								<div class="inside">
									<form action="<?php echo esc_url(admin_url('options-general.php')); ?>" method="get">
                                        <?php wp_nonce_field('save', '_just_archive_templates_nonce'); ?>
										<input type="hidden" name="tab" value="edit" />
										<input type="hidden" name="page" value="just_archive_templates_options_handle">

										<script type="text/javascript" charset="utf-8">
											jQuery( document ).ready( function() {
												// hide button only if js is enabled
												jQuery( '#choose_template_button' ).hide();
												// if js is enabled, auto-submit form on change
												jQuery( '#choose_template_name' ).change( function() {
													this.form.submit();
												} );
											});
										</script>

										<table class="form-table">
											<tbody>
												<tr>
													<th scope="row">
														<?php echo esc_html__('Template to edit', 'just-archive-templates'); ?>
													</th>
													<td>
														<select name="choose_template_name" id="choose_template_name">
															<?php foreach ($all_template_settings as $template_name => $template_settings) { ?>
																<option value="<?php echo esc_attr($template_name); ?>" <?php echo esc_attr(($template_name == $name) ? 'selected="selected"' : ''); ?>><?php echo esc_html($template_name.(($template_name == $default_template) ? ' '.__('(default)', 'just-archive-templates') : '')); ?></option>
															<?php } ?>
														</select>
													</td>
												</tr>
											</tbody>
										</table>

										<p class="submit" id="choose_template_button">
											<input type="submit" class="button-primary" value="<?php esc_html_e('Choose Template', 'just-archive-templates'); ?>" />
										</p>

										<br class="clear" />

									</form>
								</div> <!-- .inside -->

							</div> <!-- #switch_template -->
						<?php } ?>

						<div id="settings" class="postbox">
							<h3>
								<span><?php
                                // Translators: 1: the template name
                                echo esc_html(wp_sprintf(__('Settings for "%1s" Template', 'just-archive-templates'), $name)); ?></span>
							</h3>
							<div class="inside">

								<table class="form-table">
									<tbody>
										<tr valign="top">
											<th scope="row">
												<h4><?php echo esc_html__('Template', 'just-archive-templates'); ?></h4>
											</th>
                                            <td>
                                                <?php if ($name == self::get_default_template_name()) { ?>
                                                    <?php esc_html_e('Default Template', 'just-archive-templates'); ?>
                                                <?php } else { ?>
                                                    <form action="<?php echo esc_url(admin_url('options-general.php?page=just_archive_templates_options_handle')); ?>" method="post">
                                                        <?php wp_nonce_field('make_default', '_just_archive_templates_nonce'); ?>
                                                        <input type="hidden" name="choose_template_name" value="<?php echo esc_attr($name); ?>">
                                                        <input type="hidden" name="tab" value="edit">
                                                        <input type="hidden" name="action" value="change_default">
                                                        <input type="submit" class="button-secondary just-archive-templates-change-default" name="change_default" value="<?php esc_html_e('Set to Default', 'just-archive-templates'); ?>">

                                                    </form>
                                                <?php } ?>
                                            </td>
                                        </tr>
                                    </tbody>

                                    <form action="<?php echo esc_url(admin_url('options-general.php?page=just_archive_templates_options_handle')); ?>" method="post">
									<?php wp_nonce_field('edit', '_just_archive_templates_nonce'); ?>
									<input type="hidden" name="choose_template_name" value="<?php echo esc_attr($name); ?>">
									<input type="hidden" name="tab" value="edit">
									<input type="hidden" name="action" value="edit">


									<table class="form-table">
										<tbody>
											<tr>
												<th scope="row">
													<?php echo esc_html__('Before', 'just-archive-templates'); ?>
												</th>
												<td valign="top">
													<div id="just_archive_templates_template_before_editor"><?php echo htmlentities($settings['template_before']); ?></div>
													<textarea name="<?php echo esc_attr($field_name); ?>[template_before]" rows="6" class="large-text" id="just_archive_templates_template_before"><?php echo $settings['template_before']; ?></textarea>
													<p>
														<small><?php echo esc_html__('Add HTML to be displayed before the archive loop.', 'just-archive-templates'); ?></small>
													</p>
												</td>
											</tr>
											<tr>
												<th scope="row">
													<?php echo esc_html__('Element', 'just-archive-templates'); ?>
												</th>
												<td valign="top">
													<div id="just_archive_templates_template_editor"><?php echo htmlentities($settings['template']); ?></div>
													<textarea name="<?php echo esc_attr($field_name); ?>[template]" rows="10" class="large-text" id="just_archive_templates_template"><?php echo $settings['template']; ?></textarea>
													<p>
														<small><?php echo esc_html__('Add HTML for each archive element. Use placeholder tags to display post data.', 'just-archive-templates'); ?></small>
													</p>
												</td>
											</tr>
											<tr>
												<th scope="row">
													<?php echo esc_html__('After', 'just-archive-templates'); ?>
												</th>
												<td valign="top">
													<div id="just_archive_templates_template_after_editor"><?php echo htmlentities($settings['template_after']); ?></div>
													<textarea name="<?php echo esc_attr($field_name); ?>[template_after]" rows="6" class="large-text" id="just_archive_templates_template_after"><?php echo $settings['template_after']; ?></textarea>
													<p>
														<small><?php echo esc_html__('Add HTML to be displayed after the archive loop.', 'just-archive-templates'); ?></small>
													</p>
												</td>
											</tr>
											<tr valign="top">
												<th scope="row">
													<?php echo esc_html__('Custom CSS', 'just-archive-templates'); ?>
												</th>
												<td>
													<div id="just_archive_templates_css_editor" style="height: 300px"><?php echo htmlentities($settings['css']); ?></div>
													<textarea data-mode="css" name="<?php echo esc_attr($field_name); ?>[css]" rows="10" class="large-text" id="just_archive_templates_css"><?php echo $settings['css']; ?></textarea>
												</td>
											</tr>
											<tr>
												<th scope="row">
													<?php echo esc_html__('Default Thumbnail url', 'just-archive-templates'); ?>
												</th>
												<td valign="top">
													<input type="text" name="<?php echo esc_attr($field_name); ?>[default_thumb]" value="<?php echo esc_attr($settings['default_thumb']); ?>" id="just_archive_templates_default_thumb" class="large-text">
													<p>
														<small><?php echo __('If you are using the <em>%POST_THUMBNAIL|...x...%</em> placeholder and the post has no thumbnail, then this image will be used.', 'just-archive-templates'); ?></small>
													</p>
												</td>
											</tr>
											<tr>
												<th scope="row">
													<?php echo esc_html__('Template Name', 'just-archive-templates'); ?>
												</th>
												<td valign="top">
													<input type="text" name="<?php echo esc_attr($field_name); ?>[name]" value="<?php echo esc_attr($settings['name']); ?>" id="just_archive_templates_name" class="large-text">
													<p>
														<small><?php echo __('This name will be used in the shortcode to identify the template.<br/>Example: If you name the template "rockstar", then you can use it with a shortcode like <em>[ArchiveTemplate template="rockstar" category="..."]</em>', 'just-archive-templates'); ?></small>
													</p>
												</td>
											</tr>
										</tbody>
									</table>

									<p class="submit">
										<input type="submit" class="button-primary just-archive-templates-save" value="<?php esc_html_e('Save Changes', 'just-archive-templates'); ?>" />
										<input type="submit" class="button-secondary just-archive-templates-delete" name="delete" value="<?php esc_html_e('Delete Permanently', 'just-archive-templates'); ?>">
									</p>

									<br class="clear" />

								</form>
							</div> <!-- .inside -->
						</div> <!-- #settings -->
					</div> <!-- #post-body-content -->
				</div> <!-- #post-body -->
			<?php
        }
    }
}
