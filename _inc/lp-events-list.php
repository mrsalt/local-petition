<?php
/**
 * The Events Calendar List view: show the next upcoming event plus the N-1 most
 * recent past events (N = "events per page"), newest first (upcoming at top).
 *
 * Uses only a public Events Calendar filter, so it survives Events Calendar updates.
 */

const LP_EVENTS_LIST_OPTION = 'lp_events_recent_past';

add_action('admin_init', function () {
    register_setting('lp_events_list', LP_EVENTS_LIST_OPTION, [
        'type' => 'boolean',
        'sanitize_callback' => 'rest_sanitize_boolean',
        'default' => false,
    ]);
});

add_action('admin_menu', function () {
    add_submenu_page(
        'lp-route-map',
        'Events List',
        'Events List',
        'manage_options',
        'lp-events-list',
        function () {
            ?>
            <div class="wrap">
                <h1>Events List</h1>
                <form method="post" action="options.php">
                    <?php settings_fields('lp_events_list'); ?>
                    <label>
                        <input type="hidden" name="<?php echo esc_attr(LP_EVENTS_LIST_OPTION); ?>" value="0">
                        <input type="checkbox" name="<?php echo esc_attr(LP_EVENTS_LIST_OPTION); ?>" value="1" <?php checked(get_option(LP_EVENTS_LIST_OPTION)); ?>>
                        In the Events Calendar List view (and <code>[tribe_events view="list"]</code>) and the Avada "Events" element, show the next upcoming event
                        plus the most recent past events, filling the rest of the "events per page" count (N) with past events (N-1).
                        Newest at the top, oldest at the bottom.
                    </label>
                    <?php submit_button(); ?>
                </form>
            </div>
            <?php
        }
    );
}, 20);

add_filter('tec_events_views_v2_view_template_vars', function ($vars, $view) {
    if (!get_option(LP_EVENTS_LIST_OPTION) || 'list' !== $view::get_view_slug()) {
        return $vars;
    }

    $context = $view->get_context();

    // Leave explicit "past events" browsing and later pages alone.
    if ('past' === $context->get('event_display_mode') || (int) $context->get('page', 1) > 1) {
        return $vars;
    }

    $n = $view->get_events_per_page();
    $base = ['hidden_from_upcoming' => false];

    if ($cat = $context->get(Tribe__Events__Main::TAXONOMY)) {
        $base[Tribe__Events__Main::TAXONOMY] = $cat;
    }
    if ($keyword = $context->get('keyword')) {
        $base['search'] = $keyword;
    }

    $future = tribe_events()->by_args($base + [
        'ends_after' => 'now',
        'order' => 'ASC',
        'posts_per_page' => 1,
    ])->all();

    $past = $n > 1 ? tribe_events()->by_args($base + [
        'ends_before' => 'now',
        'order' => 'DESC',
        'posts_per_page' => $n - 1,
    ])->all() : [];

    // Upcoming event first, then past events from newest to oldest.
    $vars['events'] = array_merge((array) $future, (array) $past);
    $vars['next_url'] = '';
    $vars['prev_url'] = '';

    return $vars;
}, 20, 2);

/**
 * Avada/Fusion "Events" element. It does not use the Events Calendar views; it runs a plain
 * WP_Query (via fusion_cached_query(), which tags the args with `fusion_lang`) ordered by
 * _EventStartDate. Replace that query's results with 1 upcoming + (N-1) past events,
 * newest first.
 */
add_filter('the_posts', function ($posts, $query) {
    if (
        !get_option(LP_EVENTS_LIST_OPTION)
        || $query->is_main_query()
        || 'tribe_events' !== $query->get('post_type')
        || '_EventStartDate' !== $query->get('meta_key')
        || null === $query->get('fusion_lang', null)
        || $query->get('lp_events_skip')
        || (int) $query->get('paged') > 1
    ) {
        return $posts;
    }

    $n = (int) $query->get('posts_per_page');
    if ($n < 1) {
        return $posts;
    }

    $now = current_time('Y-m-d H:i:s');
    $base = [
        'post_type' => 'tribe_events',
        'post_status' => 'publish',
        'eventDisplay' => 'custom',
        'meta_key' => '_EventStartDate',
        'meta_type' => 'DATETIME',
        'orderby' => 'meta_value',
        'tax_query' => $query->get('tax_query') ?: [],
        'lp_events_skip' => true,
        'no_found_rows' => true,
    ];

    $future = (new WP_Query($base + [
        'order' => 'ASC',
        'posts_per_page' => 1,
        'meta_query' => [
            'relation' => 'OR',
            ['key' => '_EventStartDate', 'value' => $now, 'compare' => '>=', 'type' => 'DATETIME'],
            ['key' => '_EventEndDate', 'value' => $now, 'compare' => '>=', 'type' => 'DATETIME'],
        ],
    ]))->posts;

    $past = $n > 1 ? (new WP_Query($base + [
        'order' => 'DESC',
        'posts_per_page' => $n - 1,
        'meta_query' => [
            ['key' => '_EventEndDate', 'value' => $now, 'compare' => '<', 'type' => 'DATETIME'],
        ],
    ]))->posts : [];

    $merged = array_merge($future, $past);
    $query->found_posts = count($merged);
    $query->max_num_pages = 1;
    return $merged;
}, 20, 2);
