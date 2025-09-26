<?php
/**
 * Plugin Name: Ghost Latest Posts
 * Description: Affiche les derniers articles d'un site Ghost via son Content API. Fournit un shortcode et un bloc (fallback au shortcode) + page de réglages.
 * Version: 1.0.0
 * Author: Benoit NIVESSE - cyberconfiance.fr
 * License: MIT
 * Text Domain: ghost-latest-posts
 */

if (!defined("ABSPATH")) {
    exit();
}

class GLP_Plugin
{
    const OPTION_KEY = "glp_settings";
    const TRANSIENT_PREFIX = "glp_cache_";

    public function __construct()
    {
        // Admin
        add_action("admin_menu", [$this, "add_settings_page"]);
        add_action("admin_init", [$this, "register_settings"]);

        // Front
        add_shortcode("ghost_latest_posts", [$this, "shortcode_render"]);
        add_action("wp_enqueue_scripts", [$this, "enqueue_styles"]);

        // Block
        add_action("init", [$this, "register_block"]);
    }

    /**
     * Default settings on activation
     */
    public static function activate()
    {
        $defaults = [
            "ghost_base_url" => "",
            "ghost_content_key" => "",
            "default_limit" => 3,
            "cache_minutes" => 5,
            "style_variant" => "grid", // grid | list | compact
            "full_width" => false,
        ];
        $existing = get_option(self::OPTION_KEY);
        if (!$existing) {
            add_option(self::OPTION_KEY, $defaults);
        } else {
            update_option(
                self::OPTION_KEY,
                wp_parse_args($existing, $defaults),
            );
        }
    }

    public function enqueue_styles()
    {
        // External stylesheet
        wp_enqueue_style(
            "glp-styles",
            plugin_dir_url(__FILE__) . "assets/css/glp-styles.css",
            [],
            "1.2.0",
        );
    }

    /**
     * Gutenberg block (renders via shortcode to keep logic DRY)
     */
    public function register_block()
    {
        if (!function_exists("register_block_type")) {
            return;
        }
        register_block_type("ghost/latest-posts", [
            "attributes" => [
                "limit" => [
                    "type" => "number",
                    "default" => (int) $this->get_setting("default_limit", 3),
                ],
                "tag" => ["type" => "string", "default" => ""],
                "includeExcerpt" => ["type" => "boolean", "default" => true],
                "cacheMinutes" => [
                    "type" => "number",
                    "default" => (int) $this->get_setting("cache_minutes", 5),
                ],
                "styleVariant" => [
                    "type" => "string",
                    "default" => (string) $this->get_setting(
                        "style_variant",
                        "grid",
                    ),
                ],
                "fullWidth" => [
                    "type" => "boolean",
                    "default" => (bool) $this->get_setting("full_width", false),
                ],
            ],
            "render_callback" => function ($attrs) {
                $atts = [
                    "limit" => isset($attrs["limit"])
                        ? (int) $attrs["limit"]
                        : (int) $this->get_setting("default_limit", 3),
                    "tag" => isset($attrs["tag"]) ? (string) $attrs["tag"] : "",
                    "include_excerpt" => isset($attrs["includeExcerpt"])
                        ? (bool) $attrs["includeExcerpt"]
                        : true,
                    "cache_minutes" => isset($attrs["cacheMinutes"])
                        ? (int) $attrs["cacheMinutes"]
                        : (int) $this->get_setting("cache_minutes", 5),
                    "style" => isset($attrs["styleVariant"])
                        ? (string) $attrs["styleVariant"]
                        : (string) $this->get_setting("style_variant", "grid"),
                    "full_width" => isset($attrs["fullWidth"])
                        ? (bool) $attrs["fullWidth"]
                        : (bool) $this->get_setting("full_width", false),
                ];
                return $this->shortcode_render($atts);
            },
        ]);
    }

    /**
     * Shortcode: [ghost_latest_posts limit="3" tag="news" include_excerpt="true" cache_minutes="5" style="grid|list|compact" full_width="true|false"]
     */
    public function shortcode_render($atts = [])
    {
        $atts = shortcode_atts(
            [
                "limit" => (int) $this->get_setting("default_limit", 3),
                "tag" => "",
                "include_excerpt" => "true",
                "cache_minutes" => (int) $this->get_setting("cache_minutes", 5),
                "style" => (string) $this->get_setting("style_variant", "grid"),
                "full_width" => (bool) $this->get_setting("full_width", false),
            ],
            $atts,
            "ghost_latest_posts",
        );

        $limit = max(1, (int) $atts["limit"]);
        $tag = sanitize_text_field($atts["tag"]);
        $include_excerpt = filter_var(
            $atts["include_excerpt"],
            FILTER_VALIDATE_BOOLEAN,
        );
        $cache_minutes = max(0, (int) $atts["cache_minutes"]);
        $style = sanitize_key($atts["style"]);
        if (!in_array($style, ["grid", "list", "compact"], true)) {
            $style = "grid";
        }
        $full_width = filter_var($atts["full_width"], FILTER_VALIDATE_BOOLEAN);

        $posts = $this->get_posts_from_ghost($limit, $tag, $cache_minutes);
        if (is_wp_error($posts)) {
            return "<p>" . esc_html($posts->get_error_message()) . "</p>";
        }
        if (empty($posts)) {
            return "<p>" .
                esc_html__("Aucun article trouvé.", "ghost-latest-posts") .
                "</p>";
        }

        ob_start();
        $classes = "glp-list glp--" . esc_attr($style);
        if ($full_width) {
            $classes .= " glp--full";
        }
        echo '<ul class="' . $classes . '">';
        foreach ($posts as $p) {
            $title = isset($p["title"]) ? $p["title"] : "";
            $url = isset($p["url"]) ? $p["url"] : "";
            if (!$url) {
                $base = trailingslashit($this->get_setting("ghost_base_url"));
                $slug = isset($p["slug"]) ? $p["slug"] : "";
                $url = $base && $slug ? $base . $slug . "/" : "";
            }
            $img = isset($p["feature_image"]) ? $p["feature_image"] : "";
            $excerpt = isset($p["excerpt"]) ? $p["excerpt"] : "";
            $published = isset($p["published_at"]) ? $p["published_at"] : "";
            $date = $published
                ? date_i18n(get_option("date_format"), strtotime($published))
                : "";

            echo '<li class="glp-item">';
            if (!empty($img)) {
                echo '<a href="' .
                    esc_url($url) .
                    '"><img class="glp-thumb" src="' .
                    esc_url($img) .
                    '" alt="" loading="lazy"></a>';
            }
            echo '<div class="glp-content">';
            echo '<h4 class="glp-title"><a href="' .
                esc_url($url) .
                '">' .
                esc_html($title) .
                "</a></h4>";
            if ($date) {
                echo '<div class="glp-meta">' . esc_html($date) . "</div>";
            }
            if ($include_excerpt && $excerpt) {
                echo '<p class="glp-excerpt">' . esc_html($excerpt) . "</p>";
            }
            echo "</div>";
            echo "</li>";
        }
        echo "</ul>";

        return ob_get_clean();
    }

    /**
     * Core fetcher with transient cache
     */
    private function get_posts_from_ghost($limit, $tag, $cache_minutes)
    {
        $base = rtrim((string) $this->get_setting("ghost_base_url"), "/");
        $key = (string) $this->get_setting("ghost_content_key");

        if (empty($base) || empty($key)) {
            return new WP_Error(
                "glp_missing_config",
                __(
                    'Configurez d\'abord l\'URL et la clé API Ghost dans Réglages → Ghost Latest Posts.',
                    "ghost-latest-posts",
                ),
            );
        }

        $cache_key =
            self::TRANSIENT_PREFIX .
            md5(json_encode([$base, $key, $limit, $tag]));
        if ($cache_minutes > 0) {
            $cached = get_transient($cache_key);
            if ($cached) {
                return $cached;
            }
        }

        $endpoint = $base . "/ghost/api/content/posts/";
        $args = [
            "key" => $key,
            "limit" => $limit,
            "order" => "published_at desc",
        ];
        if (!empty($tag)) {
            $args["filter"] = "tag:" . $tag;
        }

        $url = add_query_arg(array_map("rawurlencode", $args), $endpoint);

        $response = wp_remote_get($url, [
            "timeout" => 12,
            "headers" => [
                "Accept" => "application/json",
                "User-Agent" =>
                    "GLP-WordPress/" .
                    (defined("WP_VERSION") ? WP_VERSION : "6"),
            ],
        ]);

        if (is_wp_error($response)) {
            return new WP_Error(
                "glp_http_error",
                sprintf(
                    __("Erreur HTTP: %s", "ghost-latest-posts"),
                    $response->get_error_message(),
                ),
            );
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($code < 200 || $code >= 300) {
            return new WP_Error(
                "glp_bad_status",
                sprintf(
                    __("Réponse API (%d): %s", "ghost-latest-posts"),
                    $code,
                    esc_html($body),
                ),
            );
        }

        $json = json_decode($body, true);
        if (!is_array($json)) {
            return new WP_Error(
                "glp_bad_json",
                __(
                    'Réponse JSON invalide de l\'API Ghost.',
                    "ghost-latest-posts",
                ),
            );
        }

        $posts =
            isset($json["posts"]) && is_array($json["posts"])
                ? $json["posts"]
                : [];

        if ($cache_minutes > 0) {
            set_transient(
                $cache_key,
                $posts,
                MINUTE_IN_SECONDS * $cache_minutes,
            );
        }

        return $posts;
    }

    /** Admin: settings page */
    public function add_settings_page()
    {
        add_options_page(
            __("Ghost Latest Posts", "ghost-latest-posts"),
            __("Ghost Latest Posts", "ghost-latest-posts"),
            "manage_options",
            "glp-settings",
            [$this, "render_settings_page"],
        );
    }

    public function register_settings()
    {
        register_setting(self::OPTION_KEY, self::OPTION_KEY, [
            "type" => "array",
            "sanitize_callback" => [$this, "sanitize_settings"],
        ]);

        add_settings_section(
            "glp_main",
            __("Paramètres API Ghost", "ghost-latest-posts"),
            function () {
                echo "<p>" .
                    esc_html__(
                        'Renseignez l\'URL de votre site Ghost et la clé Content API (en lecture) depuis le tableau de bord Ghost.',
                        "ghost-latest-posts",
                    ) .
                    "</p>";
            },
            "glp-settings",
        );

        add_settings_field(
            "ghost_base_url",
            __("URL du site Ghost", "ghost-latest-posts"),
            function () {
                $v = esc_url($this->get_setting("ghost_base_url", ""));
                echo '<input type="url" name="' .
                    esc_attr(self::OPTION_KEY) .
                    '[ghost_base_url]" value="' .
                    $v .
                    '" class="regular-text" placeholder="https://mon-ghost.tld" required />';
            },
            "glp-settings",
            "glp_main",
        );

        add_settings_field(
            "ghost_content_key",
            __("Clé Content API", "ghost-latest-posts"),
            function () {
                $v = esc_attr($this->get_setting("ghost_content_key", ""));
                echo '<input type="text" name="' .
                    esc_attr(self::OPTION_KEY) .
                    '[ghost_content_key]" value="' .
                    $v .
                    '" class="regular-text" placeholder="xxxxxxxxxxxxxxxx" required />';
            },
            "glp-settings",
            "glp_main",
        );

        add_settings_field(
            "default_limit",
            __('Nombre d\'articles par défaut', "ghost-latest-posts"),
            function () {
                $v = (int) $this->get_setting("default_limit", 3);
                echo '<input type="number" min="1" max="50" name="' .
                    esc_attr(self::OPTION_KEY) .
                    '[default_limit]" value="' .
                    esc_attr($v) .
                    '" />';
            },
            "glp-settings",
            "glp_main",
        );

        add_settings_field(
            "cache_minutes",
            __("Durée du cache (minutes)", "ghost-latest-posts"),
            function () {
                $v = (int) $this->get_setting("cache_minutes", 5);
                echo '<input type="number" min="0" max="1440" name="' .
                    esc_attr(self::OPTION_KEY) .
                    '[cache_minutes]" value="' .
                    esc_attr($v) .
                    '" />';
                echo '<p class="description">' .
                    esc_html__(
                        "0 pour désactiver le cache transitoire.",
                        "ghost-latest-posts",
                    ) .
                    "</p>";
            },
            "glp-settings",
            "glp_main",
        );

        add_settings_field(
            "style_variant",
            __('Style d\'affichage', "ghost-latest-posts"),
            function () {
                $current = (string) $this->get_setting("style_variant", "grid");
                echo '<select name="' .
                    esc_attr(self::OPTION_KEY) .
                    '[style_variant]">';
                $options = [
                    "grid" => __("Grille (cartes)", "ghost-latest-posts"),
                    "list" => __("Liste", "ghost-latest-posts"),
                    "compact" => __(
                        "Compact (cartes serrées)",
                        "ghost-latest-posts",
                    ),
                ];
                foreach ($options as $val => $label) {
                    printf(
                        '<option value="%s" %s>%s</option>',
                        esc_attr($val),
                        selected($current, $val, false),
                        esc_html($label),
                    );
                }
                echo "</select>";
                echo '<p class="description">' .
                    esc_html__(
                        'Choisit le style par défaut ; surcharge possible via l\'attribut "style" du shortcode ou du bloc.',
                        "ghost-latest-posts",
                    ) .
                    "</p>";
            },
            "glp-settings",
            "glp_main",
        );

        add_settings_field(
            "full_width",
            __("Pleine largeur", "ghost-latest-posts"),
            function () {
                $current = (bool) $this->get_setting("full_width", false);
                echo '<label><input type="checkbox" name="' .
                    esc_attr(self::OPTION_KEY) .
                    '[full_width]" value="1" ' .
                    checked($current, true, false) .
                    " /> " .
                    esc_html__(
                        "Forcer la grille en pleine largeur",
                        "ghost-latest-posts",
                    ) .
                    "</label>";
                echo '<p class="description">' .
                    esc_html__(
                        "La grille occupera 100% de la largeur du bloc. Utilisez l’alignement “Large”/“Pleine largeur” du bloc si le thème le supporte.",
                        "ghost-latest-posts",
                    ) .
                    "</p>";
            },
            "glp-settings",
            "glp_main",
        );
    }

    public function sanitize_settings($input)
    {
        $out = [];
        $out["ghost_base_url"] = isset($input["ghost_base_url"])
            ? esc_url_raw(trim($input["ghost_base_url"]))
            : "";
        $out["ghost_content_key"] = isset($input["ghost_content_key"])
            ? sanitize_text_field($input["ghost_content_key"])
            : "";
        $out["default_limit"] = isset($input["default_limit"])
            ? max(1, (int) $input["default_limit"])
            : 3;
        $out["cache_minutes"] = isset($input["cache_minutes"])
            ? max(0, (int) $input["cache_minutes"])
            : 5;
        $out["full_width"] = !empty($input["full_width"]) ? true : false;
        $style = isset($input["style_variant"])
            ? sanitize_key($input["style_variant"])
            : "grid";
        $out["style_variant"] = in_array(
            $style,
            ["grid", "list", "compact"],
            true,
        )
            ? $style
            : "grid";
        return $out;
    }

    public function render_settings_page()
    {
        if (!current_user_can("manage_options")) {
            return;
        }
        echo '<div class="wrap">';
        echo "<h1>" .
            esc_html__("Ghost Latest Posts", "ghost-latest-posts") .
            "</h1>";
        echo '<form method="post" action="options.php">';
        settings_fields(self::OPTION_KEY);
        do_settings_sections("glp-settings");
        submit_button(
            __("Enregistrer les modifications", "ghost-latest-posts"),
        );
        echo "</form>";
        echo "<hr/>";
        echo "<h2>" . esc_html__("Utilisation", "ghost-latest-posts") . "</h2>";
        echo '<p><code>[ghost_latest_posts limit="3" style="grid" full_width="true"]</code></p>';
        echo "</div>";
    }

    private function get_setting($key, $default = "")
    {
        $opts = get_option(self::OPTION_KEY, []);
        return isset($opts[$key]) ? $opts[$key] : $default;
    }
}

register_activation_hook(__FILE__, ["GLP_Plugin", "activate"]);
add_action("plugins_loaded", function () {
    load_plugin_textdomain(
        "ghost-latest-posts",
        false,
        dirname(plugin_basename(__FILE__)) . "/languages",
    );
    new GLP_Plugin();
});
