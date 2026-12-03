add_action('wp', function () {
    if (!is_single() || get_post_type() !== 'post') {
        return;
    }

    $post_id = get_queried_object_id();
    if (!$post_id) {
        return;
    }

    $cookie = 'kw_viewed_' . $post_id;
    if (!isset($_COOKIE[$cookie])) {
        $views = (int) get_post_meta($post_id, 'kw_story_views', true);
        update_post_meta($post_id, 'kw_story_views', $views + 1);
        setcookie($cookie, '1', time() + 6 * HOUR_IN_SECONDS, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true);
    }
});

function kw_story_views($post_id = null) {
    $post_id = $post_id ?: get_the_ID();
    return max(0, (int) get_post_meta($post_id, 'kw_story_views', true));
}

/**
 * Parse both supported title patterns, including the site's current format:
 * "Series Name Part 2 – English suffix" and "Series Name – Part 2 | suffix".
 */
function kw_parse_series_part_title($title) {
    $title = trim(wp_strip_all_tags((string) $title));

    // English: "Series Part 2", "Series Part 2 - suffix", or "Series - Part 2 | suffix".
    $patterns = [
        '/^(.*?)\s+Part\s*(\d+)(?:\s*[-–—|]\s*.*)?$/iu',
        '/^(.*?)\s*[-–—|]\s*Part\s*(\d+)(?:\s*[-–—|]\s*.*)?$/iu',
        // Hindi: "Series भाग 2", optionally followed by a suffix.
        '/^(.*?)\s+भाग\s*(\d+)(?:\s*[-–—|]\s*.*)?$/iu',
    ];

    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $title, $match)) {
            $series_title = trim(preg_replace('/\s*[-–—|]\s*$/u', '', trim($match[1])));
            $part_number = (int) $match[2];
            if ($series_title !== '' && $part_number > 0) {
                return [
                    'series_title' => $series_title,
                    'part_number'  => $part_number,
                ];
            }
        }
    }

    return null;
}

function kw_normalize_series_title($title) {
    $title = remove_accents(strtolower(trim((string) $title)) );
    $title = preg_replace('/[–—-]+/u', ' ', $title);
    return trim(preg_replace('/\s+/u', ' ', $title));
}


/**
 * Build dynamic navigation for all published parts of a story series.
 * Series membership is determined by the existing title parser.
 */
function kw_build_dynamic_series_navigation($post_id) {
    $post_id = (int) $post_id;

    if (!$post_id || get_post_type($post_id) !== 'post') {
        return '';
    }

    // Parse the current post title.
    $current_title = get_the_title($post_id);
    $current = kw_parse_series_part_title($current_title);

    // Ordinary stories without a recognised part number need no navigation.
    if (!$current || (int) $current['part_number'] < 1) {
        return '';
    }

    $series_key = kw_normalize_series_title($current['series_title']);

    if ($series_key === '') {
        return '';
    }

    /*
     * Fetch all published posts, not just the first 1,000.
     * suppress_filters prevents unrelated query filters from hiding siblings.
     */
    $candidate_query = new WP_Query([
        'post_type'              => 'post',
        'post_status'            => 'publish',
        'posts_per_page'         => -1,
        'orderby'                => 'ID',
        'order'                  => 'ASC',
        'no_found_rows'          => true,
        'ignore_sticky_posts'    => true,
        'suppress_filters'       => false,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
    ]);
    $candidates = $candidate_query->posts;

    $parts = [];

    foreach ($candidates as $candidate) {
        $parsed = kw_parse_series_part_title($candidate->post_title);

        if (!$parsed) {
            continue;
        }

        // Only include posts whose parsed series title matches this series.
        if (
            kw_normalize_series_title($parsed['series_title'])
            !== $series_key
        ) {
            continue;
        }

        $number = (int) $parsed['part_number'];

        if ($number < 1) {
            continue;
        }

        // Keep one published post per part number.
        // Prefer the current post if a duplicate number exists.
        if (
            !isset($parts[$number])
            || (int) $candidate->ID === $post_id
        ) {
            $parts[$number] = [
                'id'     => (int) $candidate->ID,
                'number' => $number,
                'url'    => get_permalink($candidate->ID),
            ];
        }
    }

    // Guarantee that the current published post is represented.
    $current_number = (int) $current['part_number'];

    $parts[$current_number] = [
        'id'     => $post_id,
        'number' => $current_number,
        'url'    => get_permalink($post_id),
    ];

    // Display parts in numerical order: 1, 2, 3, 4...
    ksort($parts, SORT_NUMERIC);

    // Do not display series navigation for a single-part story.
   
    // Ordinary single-part stories should have no series navigation.
    if (count($parts) < 2) {
        return '';
    }


    $links = [];

    foreach ($parts as $part) {
        $number = (int) $part['number'];

        if ($number === $current_number) {
            $links[] =
                '<span class="kw-series-current" aria-current="page">'
                . 'Part ' . $number
                . '</span>';
        } else {
            $links[] =
                '<a href="' . esc_url($part['url']) . '">'
                . 'Part ' . $number
                . '</a>';
        }
    }

    return
        '<nav class="kw-series-nav" aria-label="Story parts">'
        . '<strong class="kw-series-title">इस कहानी के सभी भाग</strong>'
        . '<div class="kw-series-links">'
        . implode(
            ' <span class="kw-series-separator">|</span> ',
            $links
        )
        . '</div>'
        . '</nav>';
}


// Replace any old, publish-time series markup with live navigation at the top and bottom.
add_filter('the_content', function ($content) {
    if (!is_singular('post')) return $content;

    $post_id = get_queried_object_id();
    if (!$post_id) return $content;

    $content = preg_replace('/<nav\b(?=[^>]*\bclass=("|\')[^"\']*\bkw-series-nav\b[^"\']*\1)[^>]*>.*?<\/nav>/is', '', $content);
    $nav = kw_build_dynamic_series_navigation($post_id);
    if ($nav === '') return $content;

    // Place the first navigation before the story body and the second immediately after it.
    if (preg_match('/<div\b[^>]*class=("|\')[^"\']*\bkw-story-body\b[^"\']*\1[^>]*>/i', $content, $body, PREG_OFFSET_CAPTURE)) {
        $body_start = $body[0][1];
        $content = substr($content, 0, $body_start) . $nav . substr($content, $body_start);
        if (preg_match('/<\/div>/i', $content, $close, PREG_OFFSET_CAPTURE, $body_start + strlen($nav) + strlen($body[0][0]))) {
            $close_end = $close[0][1] + strlen($close[0][0]);
            $content = substr($content, 0, $close_end) . $nav . substr($content, $close_end);
        }
        return $content;
    }

    // Fallback for older content that does not use the publisher's story-body wrapper.
    $related_pos = strpos($content, '<nav class="kw-story-links">');
    if ($related_pos !== false) {
        return substr($content, 0, $related_pos) . $nav . substr($content, $related_pos);
    }
    return $nav . $content . $nav;
}, 11);

add_filter('the_content', function ($content) {
    if (!is_single() || get_post_type() !== 'post' || !in_the_loop() || !is_main_query()) {
        return $content;
    }

    // Keep tracking story views internally, but do not expose counts to visitors.
    $meta = '<div class="kw-story-meta"><span>Kahani World story</span></div>';

    return $meta . $content;
}, 12);

add_shortcode('kw_latest_stories', function ($atts) {
    $atts = shortcode_atts(['posts_per_page' => 8], $atts, 'kw_latest_stories');
    $paged = max(1, (int) (get_query_var('paged') ?: get_query_var('page') ?: 1));
    $query = new WP_Query([
        'post_type' => 'post',
        'post_status' => 'publish',
        'posts_per_page' => (int) $atts['posts_per_page'],
        'paged' => $paged,
        'ignore_sticky_posts' => true,
    ]);

    ob_start();
    echo '<div class="kw-story-list">';
    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            echo '<article class="kw-story-card">';
            echo '<h2><a href="' . esc_url(get_permalink()) . '">' . esc_html(get_the_title()) . '</a></h2>';
            echo '<div class="kw-card-meta"><span>' . esc_html(get_the_date()) . '</span></div>';
            echo '<p>' . esc_html(wp_trim_words(get_the_excerpt() ?: wp_strip_all_tags(get_the_content()), 34, '...')) . '</p>';
            echo '<a class="kw-read-link" href="' . esc_url(get_permalink()) . '">पूरी कहानी पढ़ें</a>';
            echo '</article>';
        }
    } else {
        echo '<p class="kw-empty">अभी कोई कहानी उपलब्ध नहीं है.</p>';
    }
    echo '</div>';

    $links = paginate_links([
        'total' => max(1, (int) $query->max_num_pages),
        'current' => $paged,
        'type' => 'list',
        'prev_text' => '← Previous',
        'next_text' => 'Next →',
    ]);
    if ($links) {
        echo '<nav class="kw-pagination">' . $links . '</nav>';
    }
    wp_reset_postdata();

    return ob_get_clean();
});

add_shortcode('kw_popular_stories', function ($atts) {
    $atts = shortcode_atts(['posts_per_page' => 10], $atts, 'kw_popular_stories');

    $paged = max(1, (int) (get_query_var('paged') ?: get_query_var('page') ?: 1));

    $query = new WP_Query([
        'post_type' => 'post',
        'post_status' => 'publish',
        'posts_per_page' => (int) $atts['posts_per_page'],
        'paged' => $paged,
        'ignore_sticky_posts' => true,
        'meta_key' => 'kw_story_views',
        'orderby' => 'meta_value_num',
        'order' => 'DESC',
    ]);

    ob_start();

    echo '<div class="kw-story-list">';

    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();

            echo '<article class="kw-story-card">';
            echo '<h2><a href="' . esc_url(get_permalink()) . '">' . esc_html(get_the_title()) . '</a></h2>';
            echo '<div class="kw-card-meta">';
            echo '<span>' . esc_html(get_the_date()) . '</span>';
            echo '</div>';
            echo '<p>' . esc_html(wp_trim_words(get_the_excerpt() ?: wp_strip_all_tags(get_the_content()), 34, '...')) . '</p>';
            echo '<a class="kw-read-link" href="' . esc_url(get_permalink()) . '">पूरी कहानी पढ़ें</a>';
            echo '</article>';
        }
    } else {
        echo '<p class="kw-empty">अभी कोई कहानी उपलब्ध नहीं है।</p>';
    }

    echo '</div>';

    $links = paginate_links([
        'total' => max(1, (int) $query->max_num_pages),
        'current' => $paged,
        'type' => 'list',
        'prev_text' => '← Previous',
        'next_text' => 'Next →',
    ]);

    if ($links) {
        echo '<nav class="kw-pagination">' . $links . '</nav>';
    }

    wp_reset_postdata();

    return ob_get_clean();
});

add_filter('the_excerpt', function ($excerpt) {
    if (!is_category() || !in_the_loop() || !is_main_query()) {
        return $excerpt;
    }

    if (strpos($excerpt, 'class="read-more"') !== false) {
        return $excerpt;
    }

    return $excerpt
        . '<p class="kw-archive-read">'
        . '<a href="' . esc_url(get_permalink()) . '">पूरी कहानी पढ़ें</a>'
        . '</p>';
}, 20);

add_action('wp_head', function () {
    ?>
    <style id="kahaniworld-design-system">
        :root {
            --kw-bg: #ddd4b8;
            --kw-surface: #fffaf0;
            --kw-card: #fff9df;
            --kw-text: #21180f;
            --kw-muted: #6e5b43;
            --kw-border: #e4d6ad;
            --kw-brand: #0f6173;
            --kw-brand-dark: #084858;
            --kw-accent: #843f08;
            --kw-link: #85440b;
        }
        html.kw-night {
            --kw-bg: #171411;
            --kw-surface: #221d18;
            --kw-card: #2b241d;
            --kw-text: #f4ead6;
            --kw-muted: #cdbb9f;
            --kw-border: #4a3929;
            --kw-brand: #2f9ab2;
            --kw-brand-dark: #8edbea;
            --kw-accent: #c47a2c;
            --kw-link: #f0a64b;
        }
        body {
            background: var(--kw-bg) !important;
            color: var(--kw-text);
            font-family: Arial, "Noto Sans Devanagari", Mangal, sans-serif;
        }
        a { color: var(--kw-link); }
        .site-header, .main-navigation {
            background: var(--kw-surface) !important;
        }
        .site-footer, .site-info { display: none !important; }
        .site-branding, .inside-header, .inside-navigation, .site-content, .inside-site-info {
            max-width: 1060px;
        }
        .site-header .inside-header {
            padding: 16px 14px 14px !important;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
        }
        .site-branding { padding: 0 !important; }
        .main-title a, .site-branding .main-title a {
            color: var(--kw-brand-dark) !important;
            font-weight: 800;
            letter-spacing: 0;
        }
        .main-navigation {
            background: var(--kw-brand) !important;
            border: 0;
        }
        .main-navigation .main-nav ul li a {
            color: #fff !important;
            font-weight: 700;
        }
        .main-navigation .main-nav ul li:hover > a,
        .main-navigation .main-nav ul li.current-menu-item > a {
            background: rgba(0,0,0,.16) !important;
            color: #fff !important;
        }
        .site-content {
            background: var(--kw-surface);
            padding: 18px 16px !important;
            margin-top: 0;
            margin-bottom: 0;
        }
        body.home .site-content {
            padding: 0 !important;
            background: var(--kw-surface);
        }
        body.home .inside-article {
            padding: 0 !important;
            border: 0 !important;
            background: transparent !important;
        }
        .inside-article, .sidebar .widget {
            background: var(--kw-card) !important;
            border: 1px solid var(--kw-border);
            box-shadow: none;
        }
        .entry-title, .entry-title a {
            color: var(--kw-brand-dark) !important;
            line-height: 1.28;
        }
        .entry-meta, .entry-meta a {
            color: var(--kw-muted) !important;
        }
        .kw-home {
            max-width: 980px;
            margin: 0 auto;
            padding: 18px 14px 26px;
            color: var(--kw-text);
        }
        .kw-hero {
            background: linear-gradient(180deg, var(--kw-card), var(--kw-surface));
            border: 1px solid var(--kw-border);
            border-top: 6px solid var(--kw-brand);
            padding: 18px 16px 16px;
            margin: 0 0 16px;
        }
        .kw-hero h1 {
            color: var(--kw-brand-dark);
            font-size: 30px;
            line-height: 1.22;
            margin: 0 0 8px;
            font-weight: 800;
        }
        .kw-hero p {
            color: var(--kw-muted);
            font-size: 16px;
            line-height: 1.65;
            margin: 0;
        }
        .kw-quick {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin: 14px 0 22px;
        }
        .kw-btn, .kw-read-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: var(--kw-accent);
            color: #fff !important;
            border-radius: 4px;
            padding: 11px 12px;
            font-weight: 800;
            text-decoration: none;
        }
        .kw-btn.alt { background: #25201a; }
        html.kw-night .kw-btn.alt { background: #3b332b; }
        .kw-section-title {
            color: var(--kw-brand-dark);
            font-size: 22px;
            margin: 24px 0 12px;
            line-height: 1.3;
        }
        .kw-chip-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-bottom: 20px;
        }
        .kw-category-panel {
            margin: 0 0 20px;
        }
        .kw-category-panel > summary {
            display: none;
            cursor: pointer;
            background: var(--kw-brand);
            color: #fff;
            padding: 12px 14px;
            border-radius: 4px;
            font-weight: 800;
        }
        .kw-chip {
            display: block;
            background: var(--kw-card);
            border: 1px solid var(--kw-border);
            border-radius: 4px;
            color: var(--kw-text) !important;
            font-weight: 800;
            padding: 12px;
            text-decoration: none;
        }
        .kw-story-list {
            display: grid;
            gap: 14px;
            margin: 0;
        }
        .kw-story-card {
            background: var(--kw-card);
            border: 1px solid var(--kw-border);
            border-left: 5px solid var(--kw-accent);
            padding: 15px 14px;
        }
        .kw-story-card h2 {
            font-size: 21px;
            line-height: 1.34;
            margin: 0 0 8px;
        }
        .kw-story-card h2 a {
            color: var(--kw-brand-dark);
            text-decoration: none;
        }
        .kw-card-meta, .kw-story-meta {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            color: var(--kw-muted);
            font-size: 13px;
            margin: 0 0 10px;
        }
        .kw-story-card p {
            font-size: 15px;
            line-height: 1.62;
            margin: 0 0 12px;
            color: var(--kw-text);
        }

        /* Category archive card layout */
body.category .site-main {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
}

body.category .site-main > .page-header {
    grid-column: 1 / -1;
}

body.category .site-main > article {
    background: var(--kw-card);
    border: 1px solid var(--kw-border);
    border-left: 5px solid var(--kw-accent);
    padding: 15px 14px;
    margin: 0;
}

body.category .site-main > article .inside-article {
    padding: 0;
}

body.category .site-main > article .entry-title {
    font-size: 21px;
    line-height: 1.34;
    margin: 0 0 8px;
}

body.category .site-main > article .entry-title a {
    color: var(--kw-brand-dark);
    text-decoration: none;
}

body.category .site-main > article .entry-meta {
    color: var(--kw-muted);
    font-size: 13px;
}
body.category .kw-archive-views {
            margin-left: 8px;
}

body.category .site-main > article .entry-summary {
    font-size: 15px;
    line-height: 1.62;
    margin: 0 0 12px;
    color: var(--kw-text);
}

body.category .site-main > article .entry-summary p {
    margin: 0;
}

body.category .site-main > article footer.entry-meta {
    border-top: 1px solid var(--kw-border);
    padding-top: 9px;
    margin-top: 10px;
}

body.category .site-main > article footer.entry-meta a {
    color: var(--kw-accent);
}

@media (max-width: 700px) {
    body.category .site-main {
        grid-template-columns: 1fr;
    }
}
body.category .site-main > article .inside-article {
    background: transparent;
    border: 0;
    box-shadow: none;
    padding: 0;
}

body.category .site-main > article .entry-header,
body.category .site-main > article .entry-summary,
body.category .site-main > article footer.entry-meta {
    background: transparent;
}


body.category .kw-archive-read {
    margin: 12px 0 0;
}

body.category .kw-archive-read a {
    display: inline-block;
    background: var(--kw-accent);
    color: #fff;
    text-decoration: none;
    padding: 8px 12px;
    border-radius: 4px;
    font-weight: 600;
}

body.category .kw-archive-read a:hover {
    opacity: 0.9;
}
        
        .kw-pagination ul {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            list-style: none;
            margin: 22px 0 0;
            padding: 0;
        }
        .kw-pagination a, .kw-pagination span {
            display: block;
            background: var(--kw-card);
            border: 1px solid var(--kw-border);
            color: var(--kw-text);
            padding: 9px 12px;
            text-decoration: none;
            border-radius: 4px;
            font-weight: 700;
        }
        .kw-pagination .current {
            background: var(--kw-brand);
            color: #fff;
        }
        .kw-story-meta {
            background: var(--kw-card);
            border: 1px solid var(--kw-border);
            padding: 10px 12px;
            margin-bottom: 16px;
        }
        .kw-story-post {
            max-width: 760px;
            margin: 0 auto;
            color: var(--kw-text);
            font-family: Arial, "Noto Sans Devanagari", Mangal, sans-serif;
            font-size: 16px;
            line-height: 1.72;
        }
        .kw-story-post p {
            margin: 0 0 1.05em;
            color: var(--kw-text);
            font-size: 16px;
            line-height: 1.72;
            word-break: normal;
            overflow-wrap: normal;
            text-align: left;
        }
        .kw-story-post .kw-story-body {
            padding: 4px 0 8px;
        }
        .kw-story-post .kw-series-nav {
            margin: 16px 0;
            padding: 12px 14px;
            border: 1px solid var(--kw-border);
            border-radius: 8px;
            background: var(--kw-card);
            font-size: 14px;
            line-height: 1.8;
            overflow-wrap: anywhere;
        }
        .kw-story-post .kw-series-title {
            display: block;
            margin-bottom: 4px;
            color: var(--kw-brand-dark);
        }
        .kw-story-post .kw-series-links {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 6px;
        }
        .kw-story-post .kw-series-nav a {
            color: var(--kw-link);
            font-weight: 700;
            text-decoration: underline;
        }
        .kw-story-post .kw-series-current {
            font-weight: 700;
            color: var(--kw-text);
        }
        .kw-story-post .kw-series-separator {
            color: var(--kw-border);
        }
        .kw-story-post .kw-story-links {
            margin-top: 28px;
            padding: 16px;
            border: 1px solid var(--kw-border);
            background: var(--kw-card);
            font-size: 15px;
            line-height: 1.7;
        }
        .kw-story-post .kw-story-links strong {
            display: block;
            margin-bottom: 8px;
            color: var(--kw-brand-dark);
        }
        .kw-story-post .kw-story-links a {
            color: var(--kw-link);
            font-weight: 700;
        }
        .kw-footer {
            background: #10495a;
            margin-top: 0;
            padding: 30px 16px 84px;
            color: #fff;
        }
        .kw-footer-inner {
            max-width: 1060px;
            margin: 0 auto;
            display: grid;
            gap: 18px;
        }
        .kw-footer h3 {
            margin: 0 0 8px;
            color: #fff;
            font-size: 18px;
        }
        .kw-footer p, .kw-footer a {
            color: #f4ead6;
            font-size: 14px;
            line-height: 1.6;
        }
        .kw-footer-links {
            display: flex;
            flex-wrap: wrap;
            gap: 10px 16px;
        }
        .kw-footer-bottom {
            max-width: 1060px;
            margin: 22px auto 0;
            padding-top: 16px;
            border-top: 1px solid rgba(255,255,255,.18);
            color: #fff;
            text-align: center;
            font-size: 13px;
        }
        #kw-night-toggle {
            position: fixed;
            right: 16px;
            bottom: 16px;
            z-index: 9999;
            width: 52px;
            height: 42px;
            border: 0;
            border-radius: 999px;
            background: #2a251f;
            color: #fff;
            box-shadow: 0 6px 18px rgba(0,0,0,.25);
            cursor: pointer;
            font-size: 18px;
        }
        /* Desktop: use the available screen width instead of leaving a large empty sidebar gutter. */
        @media (min-width: 761px) {
            .grid-container { max-width: 1320px !important; }
            .site-content { max-width: 1320px !important; width: 100%; box-sizing: border-box; }
            .site-content .content-area,
            #primary.content-area { width: 100% !important; max-width: 100% !important; float: none !important; }
            #right-sidebar, #left-sidebar { display: none !important; }
            .site-content { display: block !important; }
            body.home .kw-home { max-width: 1120px; padding-left: 24px; padding-right: 24px; }
            body.category .site-main { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; }
            body.category .site-content { padding: 24px 28px !important; }
            .kw-story-list { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }
            .kw-story-card { min-width: 0; }
            .kw-footer-inner { max-width: 1120px; }
        }
        /* Keep the desktop navigation on one line where possible and allow a clean wrap on smaller desktops. */
        @media (min-width: 761px) {
            .main-navigation .inside-navigation { display: flex; align-items: center; }
            .main-navigation .main-nav { flex: 1 1 auto; min-width: 0; }
            .main-navigation .main-nav > ul { display: flex; flex-wrap: wrap; align-items: center; }
            .main-navigation .main-nav > ul > li { flex: 0 0 auto; }
            .main-navigation .main-nav > ul > li > a { padding-left: 11px; padding-right: 11px; white-space: normal; line-height: 1.35; }
        }
        /* Hide legacy counter output as a safety net; actual view metadata is retained. */
        .kw-archive-views, .kw-story-views, .kw-card-meta .view-count, .post-views, .views-count { display: none !important; }
        .kw-legal .kw-story-card { line-height: 1.7; }
        .kw-legal .kw-story-card h2 { color: var(--kw-brand-dark); margin-top: 22px; }
        .kw-legal .kw-story-card h2:first-child { margin-top: 0; }
        .kw-legal .kw-story-card ul { padding-left: 22px; }
        .kw-legal .kw-story-card li { margin-bottom: 8px; }
        .kw-legal .kw-story-card a { overflow-wrap: anywhere; }
        @media (max-width: 760px) {
            .main-navigation .main-nav > ul > li > a { white-space: normal; }
        }

        @media (max-width: 760px) {
            .site-content {
                margin-top: 0;
                padding: 12px 10px !important;
            }
            .site-header .inside-header {
                padding: 12px 12px !important;
                justify-content: center;
            }
            .site-branding { text-align: center; }
            .main-title { font-size: 28px; }
            .main-navigation .menu-toggle {
                color: #fff !important;
                font-weight: 700;
            }
            .kw-home { padding: 12px 10px 22px; }
            .kw-hero h1 { font-size: 27px; }
            .kw-category-panel > summary { display: block; }
            .kw-category-panel:not([open]) .kw-chip-grid { display: none; }
            .kw-chip-grid { grid-template-columns: 1fr; margin-top: 10px; }
            .kw-quick { grid-template-columns: 1fr 1fr; }
            .kw-story-card h2 { font-size: 20px; }
        }
        @media (min-width: 820px) {
            .kw-story-list { grid-template-columns: 1fr 1fr; }
            .kw-chip-grid { grid-template-columns: repeat(3,1fr); }
            .kw-footer-inner { grid-template-columns: 1.2fr 1fr 1fr; }
        }
        /* Category-page ExoClick outstream placement */
body.category .kw-category-outstream {
    grid-column: 1 / -1;
    width: 100%;
    max-width: 100%;
    min-width: 0;
    margin: 8px auto 16px;
    overflow: hidden;
}
    </style>
    <script>
        (function () {
            try {
                if (localStorage.getItem('kwNightMode') === '1') {
                    document.documentElement.classList.add('kw-night');
                }
            } catch (e) {}
        })();
    </script>
    <?php
});

add_action('wp_footer', function () {
    ?>
    <footer class="kw-footer" role="contentinfo">
        <div class="kw-footer-inner">
            <section>
                <h3>Kahani World</h3>
                 <p>Hindi sex story aur adult kahani ka roz badhta collection: bhabhi, aunty, padosan, village aur real stories, multi-part series ke saath.</p>
    <p>Kahani World ki sabhi kahaniyon ke paatr adult hain. Yahan ki kahaniyan sirf manoranjan ke liye hain, aur sirf 18+ readers ke liye.</p>
            </section>
            <section>
                <h3>Explore</h3>
                <div class="kw-footer-links">
                    <a href="/new-stories/">New Sex Stories</a>
                    <a href="/most-popular-stories/">Most Popular Sex Stories</a>
                    <a href="/category/hindi-adult-stories/">Hindi Adult Stories</a>
                    <a href="/category/desi-stories/">Desi Sex Stories</a>
                    <a href="/category/village-stories/">Village Sex Stories</a>
                    <a href="/category/real-stories/">Real Sex Stories</a>
                    <a href="/category/romantic-stories/">Romantic Sex Stories</a>
                    <a href="/category/hindi-sex-story/">Hindi Sex Stories</a>
                    <a href="/category/bhabhi-sex-story/">Bhabhi Sex Story</a>
                </div>
            </section>
            <section>
                <h3>Business</h3>
                <div class="kw-footer-links">
                    <a href="/about/">About</a>
                    <a href="/contact/">Contact</a>
                    <a href="/advertise/">Advertise</a>
                    <a href="/privacy-policy/">Privacy Policy</a>
                    <a href="/cookies-policy/">Cookies Policy</a>
                    <a href="/terms-of-use/">Terms of Use</a>
                    <a href="/dmca/">DMCA &amp; Copyright Policy</a>
                    <a href="/2257-compliance/">18 U.S.C. § 2257 Compliance</a>
                </div>
            </section>
        </div>
        <div class="kw-footer-bottom">© <?php echo esc_html(date('Y')); ?> Kahani World</div>
    </footer>
    <button id="kw-night-toggle" type="button" aria-label="Toggle night mode">☾</button>
    <script>
        (function () {
            var button = document.getElementById('kw-night-toggle');
            if (!button) return;
            function sync() {
                button.textContent = document.documentElement.classList.contains('kw-night') ? '☀' : '☾';
            }
            sync();
            button.addEventListener('click', function () {
                document.documentElement.classList.toggle('kw-night');
                try {
                    localStorage.setItem('kwNightMode', document.documentElement.classList.contains('kw-night') ? '1' : '0');
                } catch (e) {}
                sync();
            });
        })();
    </script>
    <?php
}, 99);

add_filter('generate_comments_title_output', function ($output, $comments_title, $comments_number) {
    return '<h3 class="comments-title">Comments</h3>';
}, 10, 3);
/* View counts remain stored internally for sorting/analytics, but are hidden from visitors. */


/* Show story tags directly after the story content */
// add_action('generate_after_entry_content', function () {
//     if (!is_singular('post')) {
//         return;
//     }

//     $tags = get_the_tags(get_queried_object_id());

//     if (empty($tags) || is_wp_error($tags)) {
//         return;
//     }

//     echo '<div class="kw-story-tags">';
//     echo '<strong>Tags:</strong> ';

//     $links = [];

//     foreach ($tags as $tag) {
//         $links[] = '<a href="' .
//             esc_url(get_tag_link($tag->term_id)) . '">' .
//             esc_html($tag->name) .
//             '</a>';
//     }

//     echo implode(', ', $links);
//     echo '</div>';
// }, 20);

/* Hide only the original duplicate tag list */
add_action('wp_head', function () {
    if (!is_singular('post')) {
        return;
    }
    ?>
    <style>
        body.single-post footer.entry-meta .tags-links {
            display: none !important;
        }

        .kw-story-tags {
            margin: 18px 0 24px;
            padding: 12px 14px;
            border: 1px solid var(--kw-border);
            background: var(--kw-card);
            color: var(--kw-text);
            line-height: 1.8;
        }

        .kw-story-tags strong {
            color: var(--kw-brand-dark);
            margin-right: 6px;
        }

        .kw-story-tags a {
            color: var(--kw-link);
        }
    </style>
    <?php
}, 99);


/* JuicyAds story placements: single posts only; homepage/archive pages are excluded. */
// function kw_juicyads_render_slot($zone_id, $placement) {
//     $zone_id = (string) $zone_id;
//     // An unset/invalid zone ID fails closed, so no placeholder or broken ad is shown.
//     if (!preg_match('/^[0-9]+$/', $zone_id) || (int) $zone_id < 1) {
//         return '';
//     }

//     $class = 'kw-juicyads-slot kw-juicyads-slot--' . sanitize_html_class($placement);
//     $id = (int) $zone_id;

//     // Keep JuicyAds' supplied tag structure intact; each placement must have its own zone ID.
//     return '<div class="' . esc_attr($class) . '" aria-label="Advertisement">'
//         . '<script type="text/javascript" data-cfasync="false" async src="https://poweredby.jads.co/js/jads.js"></script>'
//         . '<ins id="' . $id . '" data-width="300" data-height="100"></ins>'
//         . '<script type="text/javascript" data-cfasync="false" async>(adsbyjuicy = window.adsbyjuicy || []).push({\'adzone\':' . $id . '});</script>'
//         . '</div>';
// }

function kw_juicyads_render_slot($zone_id, $placement) {
    return '';
}

function kw_juicyads_mid_story_zone_id() {
    return '1129491'; // Existing mobile 300x100 zone.
}

function kw_juicyads_related_top10_zone_id() {
    return '1129494'; // Create a separate mobile 300x100 zone for this position.
}

add_filter('the_content', function ($content) {
    if (!is_single() || get_post_type() !== 'post' || !in_the_loop() || !is_main_query()) {
        return $content;
    }

    //$ad = kw_juicyads_render_slot(kw_juicyads_mid_story_zone_id(), 'mid-story');
    $ad = '<script async type="application/javascript" src="https://a.magsrv.com/ad-provider.js"></script>'
    . '<ins class="eas6a97888e37" data-zoneid="6063706"></ins>'
    . '<script>(AdProvider = window.AdProvider || []).push({"serve": {}});</script>';
    if ($ad === '') {
        return $content;
    }

    // Only count story paragraphs before Related Stories, not links/tags below the story.
    $story_end = strlen($content);
    if (preg_match('/<nav\b[^>]*class=("|\')[^"\']*\bkw-story-links\b[^"\']*\1[^>]*>/i', $content, $nav, PREG_OFFSET_CAPTURE)) {
        $story_end = $nav[0][1];
    }
    $story = substr($content, 0, $story_end);
    preg_match_all('/<p\b[^>]*>.*?<\/p>/is', $story, $paragraphs, PREG_OFFSET_CAPTURE);

    $word_count = 0;
    $insert_at = null;
    foreach ($paragraphs[0] as $paragraph) {
        $plain = html_entity_decode(wp_strip_all_tags($paragraph[0]), ENT_QUOTES | ENT_HTML5, get_bloginfo('charset') ?: 'UTF-8');
        preg_match_all('/[\p{L}\p{N}]+/u', $plain, $words);
        $word_count += count($words[0]);
        if ($word_count >= 700) {
            $insert_at = $paragraph[1] + strlen($paragraph[0]);
            break;
        }
    }

    // If the story has fewer than 225 words before Related Stories, skip the in-body unit.
    if ($insert_at === null) {
        return $content;
    }

    return substr($content, 0, $insert_at)
        . $ad
        . substr($content, $insert_at);
}, 18);

/* Insert story tags immediately after the related-story links */
add_filter('the_content', function ($content) {
    if (!is_singular('post') || !in_the_loop() || !is_main_query()) {
        return $content;
    }
    $content = str_replace(
    '<strong>और कहानियां पढ़ें</strong>',
    '<strong>Related Stories</strong>',
    $content
);

    $post_id = get_queried_object_id();
    $tags = get_the_tags($post_id);

    if (empty($tags) || is_wp_error($tags)) {
        return $content;
    }

    $links = [];

    foreach ($tags as $tag) {
        $links[] = '<a href="' .
            esc_url(get_tag_link($tag->term_id)) . '">' .
            esc_html($tag->name) .
            '</a>';
    }

    $tag_html = '<div class="kw-story-tags"><strong>Tags:</strong> ' .
        implode(', ', $links) .
        '</div>';

    $related_pos = strpos($content, '<nav class="kw-story-links">');

if ($related_pos !== false) {
    return substr($content, 0, $related_pos) .
        $tag_html .
        substr($content, $related_pos);
}

$closing = strrpos($content, '</article>');

if ($closing !== false) {
    return substr($content, 0, $closing) .
        $tag_html .
        substr($content, $closing);
}

    return $content . $tag_html;
}, 20);



/* Manually curated Best Stories list */
add_filter('the_content', function ($content) {
    if (!is_singular('post') || !in_the_loop() || !is_main_query()) {
        return $content;
    }

    // Keep the first 10 as your preferred editorial order.
    // The extra slugs are backups if a story is missing or is the current post.
    $best_story_slugs = [
        'bhaiya-ki-saali-ki-khet-ki-med-par-akhiri-chudai',
        'padosi-sandeep-aur-fatima-hindi-sex-story-part1',
        'delivery-boy-rajat-burka-wife-sex-story',
        'gaon-charwaha-kalua-chachi-anokha-raaz',
        'meena-ki-chudai-hindi-sex-story-movie-hall',
        'chachi-ki-suhagraat-village-sex-story',
        'maa-ki-chudi-beti-ke-saamne-hindi-sex-story',
        'hindi-sex-stories-cuck-threesome',
        'bathua-ke-khet-kohre-wali-mulakat-gaon-ki-ladki-hindi-adult-story',
        'muslim-girl-sara-fucking-story',
        'train-mein-akeli-bhabhi-teen-raatein-hindi-adult-story',

        // Backup stories
        'gaon-ki-chudai-hindi-sex-story-garmi-chhutti',
        'desi-hindi-story-barish-ki-raat-ayesha',
        'moti-aunty-hindi-sex-story',
    ];

    $current_post_id = get_queried_object_id();
    $items = [];
    $seen_ids = [];

    foreach ($best_story_slugs as $slug) {
        if (count($items) >= 10) {
            break;
        }

        $post = get_page_by_path($slug, OBJECT, 'post');

        if (
            !$post ||
            $post->post_status !== 'publish' ||
            (int) $post->ID === (int) $current_post_id ||
            in_array((int) $post->ID, $seen_ids, true)
        ) {
            continue;
        }

        $seen_ids[] = (int) $post->ID;

        $items[] = '<li><a href="' .
            esc_url(get_permalink($post->ID)) . '">' .
            esc_html(get_the_title($post->ID)) .
            '</a></li>';
    }

    if (empty($items)) {
        return $content;
    }

    $best_html = '<section class="kw-best-stories">';
    $best_html .= '<h2>Top 10 Stories on Kahani World</h2><ol>';
    $best_html .= implode('', $items);
    $best_html .= '</ol></section>';

    // Inject the second ad directly before Top 10, so its position remains correct
    // whether the post content contains an article wrapper or not.
    $related_top10_ad = kw_juicyads_render_slot(kw_juicyads_related_top10_zone_id(), 'related-top10');
    if ($related_top10_ad !== '') {
        $best_html = $related_top10_ad . $best_html;
    }

    // Insert after the related-story links, before the closing article.
    $closing = strrpos($content, '</article>');

    if ($closing !== false) {
        return substr($content, 0, $closing) .
            $best_html .
            substr($content, $closing);
    }

    return $content . $best_html;
}, 30);

/* Best Stories styling */
add_action('wp_head', function () {
    if (!is_singular('post')) {
        return;
    }
    ?>
    <style>
        body.single-post .kw-juicyads-slot {
            display: flex;
            justify-content: center;
            align-items: center;
            max-width: 100%;
            margin: 22px auto;
            overflow: hidden;
        }

        body.single-post .kw-juicyads-slot ins {
            max-width: 100%;
        }

        .kw-best-stories {
            margin: 24px 0;
            padding: 16px;
            border: 1px solid var(--kw-border);
            background: var(--kw-card);
            color: var(--kw-text);
            line-height: 1.8;
        }

        /* .kw-best-stories h2 {
            margin: 0 0 10px;
            color: var(--kw-brand-dark);
            font-size: 15px;
            font-weight: 700;
            line-height: 1.8;
        } */
            .kw-best-stories h2 {
    margin: 0 0 10px !important;
    padding: 0 !important;
    color: var(--kw-brand-dark) !important;
    font-size: 15px !important;
    font-weight: 700 !important;
    line-height: 1.8 !important;
    text-decoration: none !important;
    border: 0 !important;
    box-shadow: none !important;
}

        .kw-best-stories ol {
            margin: 0;
            padding-left: 24px;
        }

        .kw-best-stories li {
            margin-bottom: 6px;
        }

        .kw-best-stories a {
            color: var(--kw-link);
            font-weight: 600;
        }

        

.kw-story-tags strong,
.kw-story-links > strong,
.kw-best-stories h2 {
    font-family: inherit !important;
    font-size: 15px !important;
    font-weight: 700 !important;
    line-height: 1.8 !important;
    text-decoration: none !important;
    border-bottom: none !important;
    box-shadow: none !important;
    background-image: none !important;
}

/* Remove underlines from section headings, not story links */
.kw-story-tags strong a,
.kw-story-links > strong a,
.kw-best-stories h2 a {
    text-decoration: none !important;
    border-bottom: none !important;
    box-shadow: none !important;
}
.kw-story-tags,
.kw-story-links,
.kw-best-stories {
    text-decoration: none !important;
}


/* Remove underlines from links in these three story sections */
body.single-post .kw-story-tags a,
body.single-post .kw-story-links a,
body.single-post .kw-best-stories a {
    text-decoration: none !important;
    border-bottom: 0 !important;
    box-shadow: none !important;
    background-image: none !important;
}

/* Keep links clean when hovered or focused too */
body.single-post .kw-story-tags a:hover,
body.single-post .kw-story-links a:hover,
body.single-post .kw-best-stories a:hover,
body.single-post .kw-story-tags a:focus,
body.single-post .kw-story-links a:focus,
body.single-post .kw-best-stories a:focus {
    text-decoration: none !important;
    border-bottom: 0 !important;
    box-shadow: none !important;
    background-image: none !important;
}


    </style>
    <?php
}, 99);


/* KahaniWorld: custom Previous/Next Story navigation */
add_action('generate_after_entry_content', function () {
    if (!is_singular('post')) {
        return;
    }

    $previous = get_previous_post();
    $next = get_next_post();

    if (!$previous && !$next) {
        return;
    }

    echo '<nav class="kw-story-navigation" aria-label="Story navigation">';

    if ($previous) {
        echo '<a class="kw-previous-story" href="' .
            esc_url(get_permalink($previous->ID)) . '">' .
            '<span>← Previous Story</span>' .
            '<strong>' . esc_html(get_the_title($previous->ID)) . '</strong>' .
            '</a>';
    }

    if ($next) {
        echo '<a class="kw-next-story" href="' .
            esc_url(get_permalink($next->ID)) . '">' .
            '<span>Next Story →</span>' .
            '<strong>' . esc_html(get_the_title($next->ID)) . '</strong>' .
            '</a>';
    }

    echo '</nav>';
}, 30);


/* KahaniWorld: navigation, category links and footer styling */
add_action('wp_head', function () {
    if (!is_singular('post')) {
        return;
    }
    ?>
    <style>
        /* Hide GeneratePress's original navigation */
        body.single-post footer.entry-meta nav#nav-below.post-navigation {
            display: none !important;
        }

        /* Custom Previous/Next Story cards */
        body.single-post .kw-story-navigation {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
            margin: 32px 0 24px;
        }

        body.single-post .kw-story-navigation a {
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-width: 0;
            padding: 12px;
            background: var(--kw-card);
            border: 1px solid var(--kw-border);
            border-left: 4px solid var(--kw-accent);
            color: var(--kw-link);
            line-height: 1.6;
            text-decoration: none !important;
            overflow-wrap: anywhere;
            box-sizing: border-box;
        }

        body.single-post .kw-story-navigation .kw-next-story {
            border-left: 1px solid var(--kw-border);
            border-right: 4px solid var(--kw-accent);
            text-align: right;
        }

        body.single-post .kw-story-navigation a span {
            color: var(--kw-brand-dark) !important;
            font-size: 14px;
            font-weight: 700;
        }

        body.single-post .kw-story-navigation a strong {
            color: var(--kw-link);
            font-size: 14px;
            font-weight: 600;
        }

        body.single-post .kw-story-navigation a:hover {
            border-color: var(--kw-brand);
        }

        /* Related categories: brown links with underlines */
        body.single-post .kw-seo-links,
        body.single-post .kw-seo-links strong {
            color: #24201b !important;
        }

        body.single-post .kw-seo-links a {
            color: var(--kw-link) !important;
            text-decoration: underline !important;
            border: 0 !important;
            box-shadow: none !important;
            background-image: none !important;
        }

        /* Remove redundant folder-icon category metadata */
        body.single-post footer.entry-meta .cat-links {
            display: none !important;
        }

        @media (max-width: 480px) {
            body.single-post .kw-story-navigation {
                gap: 8px;
            }

            body.single-post .kw-story-navigation a {
                padding: 10px;
            }
        }
    </style>
    <?php
}, 99);


/* KahaniWorld: ExoClick video ad after the third category story card */
add_action('generate_after_do_template_part', function () {
    if (
        !is_category()
        || !is_main_query()
        || get_post_type() !== 'post'
    ) {
        return;
    }

    static $kw_category_card_count = 0;
    static $kw_category_ad_inserted = false;

    if ($kw_category_ad_inserted) {
        return;
    }

    $kw_category_card_count++;

    if ($kw_category_card_count !== 3) {
        return;
    }

    $kw_category_ad_inserted = true;

    echo '<div class="kw-category-outstream" aria-label="Advertisement">'
        . '<script async type="application/javascript" src="https://a.magsrv.com/ad-provider.js"></script>'
        . '<ins class="eas6a97888e37" data-zoneid="6064294"></ins>'
        . '<script>(AdProvider = window.AdProvider || []).push({"serve": {}});</script>'
        . '</div>';
}, 20);
	
	
/**
 * KahaniWorld: ExoClick Mobile Popunder
 * Temporary 24-hour test on individual stories only.
 */
add_action('wp_footer', function () {

    if (!is_singular('post')) {
        return;
    }
    ?>

    <script type="application/javascript">
(function() {
    function randStr(e,t){for(var n="",r=t||"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz",o=0;o<e;o++)n+=r.charAt(Math.floor(Math.random()*r.length));return n}function generateContent(){return void 0===generateContent.val&&(generateContent.val="document.dispatchEvent("+randStr(4*Math.random()+3)+");"),generateContent.val}try{Object.defineProperty(document.currentScript,"innerHTML",{get:generateContent}),Object.defineProperty(document.currentScript,"textContent",{get:generateContent})}catch(e){};

    //version 21.0.0

    var adConfig = {
    "ads_host": "a.pemsrv.com",
    "syndication_host": "s.pemsrv.com",
    "idzone": 6102486,
    "popup_fallback": false,
    "popup_force": false,
    "chrome_enabled": true,
    "new_tab": false,
    "frequency_period": 1440,
    "frequency_count": 1,
    "trigger_method": 3,
    "trigger_class": "",
    "trigger_delay": 0,
    "capping_enabled": true,
    "tcf_enabled": true,
    "agego_cross_site_enabled": true,
    "only_inline": false
};

window.document.querySelectorAll||(document.querySelectorAll=document.body.querySelectorAll=Object.querySelectorAll=function(e,o,t,n,i){var a=document,c=a.createStyleSheet();for(i=a.all,o=[],t=(e=e.replace(/\[for\b/gi,"[htmlFor").split(",")).length;t--;){for(c.addRule(e[t],"k:v"),n=i.length;n--;)i[n].currentStyle.k&&o.push(i[n]);c.removeRule(0)}return o});var popMagic={version:21,cookie_name:"",url:"",config:{},open_count:0,top:null,browser:null,venor_loaded:!1,venor:!1,tcfData:null,gesture:null,pressCheck:null,popupBlocked:!1,touchStart:null,pendingNavigation:null,native_ad_class:".msg-native-widget-item",remoteLicensedDomains:["exdynsrv.com",atob("ZXhvc3J2LmNvbQ=="),atob("ZXhvY2xpY2suY29t"),"opoxv.com","exacdn.com","pemsrv.com"],configTpl:{ads_host:"",syndication_host:"",idzone:"",frequency_period:720,frequency_count:1,trigger_method:1,trigger_class:"",popup_force:!1,popup_fallback:!1,chrome_enabled:!0,new_tab:!1,cat:"",tags:"",el:"",sub:"",sub2:"",sub3:"",block_ad_types:"",only_inline:!1,trigger_delay:0,capping_enabled:!0,tcf_enabled:!1,agego_cross_site_enabled:!0,cookieconsent:!0,should_fire:function(){return!0},on_redirect:null,is_remote:!1,on_venor:null},isAdsDomainLicensed:function(){for(var e=this.config.ads_host,o=this.remoteLicensedDomains.concat([".local","localhost","127.0.0.1"]),t=0;t<o.length;t++){var n=o[t];if("string"==typeof n)if("."===n.charAt(0)){var i=n,a=n.substring(1);if(e.slice(-i.length)===i||e===a)return!0}else{var c=e===n,r="."+n,p=e.slice(-r.length)===r;if(c||p)return!0}}return!1},init:function(e){if(void 0!==e.idzone&&e.idzone){void 0===e.customTargeting&&(e.customTargeting=[]),window.customTargeting=e.customTargeting||null;var o=Object.keys(e.customTargeting).filter(function(e){return e.search("ex_")>=0});for(var t in o.length&&o.forEach(function(e){return this.configTpl[e]=null}.bind(this)),this.configTpl)Object.prototype.hasOwnProperty.call(this.configTpl,t)&&(void 0!==e[t]?this.config[t]=e[t]:this.config[t]=this.configTpl[t]);if(void 0!==this.config.idzone&&""!==this.config.idzone){var n=this,i=!1,a=!1,c=!0,r=function(){!i&&a&&c&&(i=!0,n.preparePop())},p=function(){c=!0,r()};!0!==this.config.only_inline&&!0!==this.config.is_remote&&this.isAdsDomainLicensed()&&(c=!1,this.loadHosted(p),this.addEventToElement(window,"load",p)),this.checkTCFConsent(function(){a=!0,r()})}}},getCountFromCookie:function(){if(!this.config.cookieconsent)return 0;var e=popMagic.getCookie(popMagic.cookie_name),o=void 0===e?0:parseInt(e);return isNaN(o)&&(o=0),o},getLastOpenedTimeFromCookie:function(){var e=popMagic.getCookie(popMagic.cookie_name),o=null;if(e){var t=parseInt(e.split(";")[1]);o=t>0?t:0}return isNaN(o)&&(o=null),o},shouldShow:function(e){if(e=e||!1,!popMagic.config.capping_enabled){var o=!0,t=popMagic.config.should_fire;try{e||"function"!=typeof t||(o=Boolean(t()))}catch(e){console.error("Error executing should fire callback function:",e)}return o&&0===popMagic.open_count}var n=popMagic.getCountFromCookie(),i=popMagic.getLastOpenedTimeFromCookie(),a=Math.floor(Date.now()/1e3),c=i+popMagic.config.trigger_delay;return!(i&&c>a)&&!(n>=popMagic.config.frequency_count)},isCapReached:function(){return popMagic.config.capping_enabled&&popMagic.getCountFromCookie()>=popMagic.config.frequency_count},onVenor:function(e){if("function"==typeof popMagic.config.on_venor)try{popMagic.config.on_venor(e)}catch(e){}},venorShouldShow:function(){return!popMagic.config.capping_enabled||(!popMagic.venor_loaded||"0"===popMagic.venor)},setAsOpened:function(e){var o=e?e.target||e.srcElement:null,t={id:"",tagName:"",classes:"",text:"",href:"",elm:""};void 0!==o&&null!=o&&(t={id:void 0!==o.id&&null!=o.id?o.id:"",tagName:void 0!==o.tagName&&null!=o.tagName?o.tagName:"",classes:void 0!==o.classList&&null!=o.classList?o.classList:"",text:void 0!==o.outerText&&null!=o.outerText?o.outerText:"",href:void 0!==o.href&&null!=o.href?o.href:"",elm:o}),popMagic.gesture={t:Date.now(),link:null!==popMagic.findLinkElement(popMagic.getEventTarget(e))};var n=new CustomEvent("creativeDisplayed-"+popMagic.config.idzone,{detail:t});if(document.dispatchEvent(n),popMagic.config.capping_enabled){var i=popMagic.getCountFromCookie()+1,a=Math.floor(Date.now()/1e3);popMagic.config.cookieconsent&&popMagic.setCookie(popMagic.cookie_name,i+";"+a,popMagic.config.frequency_period)}else++popMagic.open_count},loadHosted:function(e){var o=document.createElement("script");for(var t in o.type="application/javascript",o.async=!0,o.src="//"+this.config.ads_host+"/popunder1000.js",o.id="popmagicldr",this.config)Object.prototype.hasOwnProperty.call(this.config,t)&&"ads_host"!==t&&"syndication_host"!==t&&"on_venor"!==t&&o.setAttribute("data-msg-"+t,this.config[t]);this.addEventToElement(o,"load",e),this.addEventToElement(o,"error",e);var n=document.getElementsByTagName("body").item(0);n.firstChild?n.insertBefore(o,n.firstChild):n.appendChild(o)},preparePop:function(){if(!0===popMagic.config.is_remote||"object"!=typeof msgJsPop101||!Object.prototype.hasOwnProperty.call(msgJsPop101,"add")){if(popMagic.top=self,popMagic.top!==self)try{top.document.location.toString()&&(popMagic.top=top)}catch(e){}if(popMagic.cookie_name="zone-cap-"+popMagic.config.idzone,popMagic.config.capping_enabled||(document.cookie=popMagic.cookie_name+"=;expires=Thu, 01 Jan 1970 00:00:01 GMT; path=/"),!popMagic.isCapReached()){var e=new XMLHttpRequest;e.onreadystatechange=function(){if(e.readyState==XMLHttpRequest.DONE){popMagic.venor_loaded=!0;var o=!1;if(200==e.status){popMagic.venor=e.responseText;try{o="1"===e.getResponseHeader("X-Adscore-Cached")}catch(e){o=!1}}else popMagic.venor="0";popMagic.onVenor(o)}};var o=("https:"!==document.location.protocol&&"http:"!==document.location.protocol?"https:":document.location.protocol)+"//"+popMagic.config.syndication_host+"/venor.php?cookieconsent="+popMagic.config.cookieconsent;!0===popMagic.config.is_remote&&(o+="&pop_cohort=popmagic&idzone="+popMagic.config.idzone),e.open("GET",popMagic.addNuvtValueToUrl(o),!0),e.withCredentials=!0;try{e.send()}catch(e){popMagic.venor_loaded=!0,popMagic.onVenor(!1)}}if(popMagic.buildUrl(),popMagic.browser=popMagic.browserDetector.getBrowserInfo(),popMagic.config.chrome_enabled||!popMagic.browser.isChrome){var t=popMagic.getPopMethod(popMagic.browser);popMagic.addEvents(t),popMagic.prefetchAgToken()}}},getPopMethod:function(e){return popMagic.config.popup_force||popMagic.config.popup_fallback&&e.isChrome&&e.versionNumber>=68&&!e.isMobile?popMagic.methods.popup:e.isMobile?popMagic.methods.default:e.isChrome?popMagic.methods.chromeTab:popMagic.methods.default},checkTCFConsent:function(e){if(this.config.tcf_enabled&&"function"==typeof window.__tcfapi){var o=this;window.__tcfapi("addEventListener",2,function(t,n){n&&(o.tcfData=t,"tcloaded"!==t.eventStatus&&"useractioncomplete"!==t.eventStatus||(window.__tcfapi("removeEventListener",2,function(){},t.listenerId),e()))})}else e()},buildUrl:function(){var e,o="https:"!==document.location.protocol&&"http:"!==document.location.protocol?"https:":document.location.protocol,t=top===self?document.URL:document.referrer,n={type:!0===this.config.is_remote?"remote":"inline",name:"popMagic",ver:this.version},i="";customTargeting&&Object.keys(customTargeting).length&&("object"==typeof customTargeting?Object.keys(customTargeting):customTargeting).forEach(function(o){"object"==typeof customTargeting?e=customTargeting[o]:Array.isArray(customTargeting)&&(e=scriptEl.getAttribute(o));var t=o.replace("data-msg-","").replace(atob("ZGF0YS1leG8t"),"");i+="&"+t+"="+e});var a=this.tcfData&&this.tcfData.gdprApplies&&!0===this.tcfData.gdprApplies?1:0;this.url=o+"//"+this.config.syndication_host+"/v1/link.php?cat="+this.config.cat+"&idzone="+this.config.idzone+"&type=8&p="+encodeURIComponent(t)+"&sub="+this.config.sub+(""!==this.config.sub2?"&sub2="+this.config.sub2:"")+(""!==this.config.sub3?"&sub3="+this.config.sub3:"")+"&block="+(!0===this.config.is_remote?"0":"1")+"&el="+this.config.el+"&tags="+this.config.tags+(""!==this.config.block_ad_types?"&block_ad_types="+this.config.block_ad_types:"")+"&scr_info="+function(e){var o=e.type+"|"+e.name+"|"+e.ver;return encodeURIComponent(btoa(o))}(n)+i+"&gdpr="+a+"&cb="+Math.floor(1e9*Math.random()),this.tcfData&&this.tcfData.tcString?this.url+="&gdpr_consent="+encodeURIComponent(this.tcfData.tcString):this.url+="&cookieconsent="+this.config.cookieconsent},addSuvtValueToUrl:function(e){var o=popMagic.getCookie("__suvt");if(o){var t=-1!==e.indexOf("?")?"&":"?";return e+t+"suvt="+o}return e},addNuvtValueToUrl:function(e){var o=popMagic.getCookie("__nuvt");if(o){var t=-1!==e.indexOf("?")?"&":"?";return e+t+"nuvt="+encodeURIComponent(o)}return e},isAgegoEnabled:function(){return"undefined"!=typeof Promise&&void 0!==window.AGEGO&&!0===this.config.agego_cross_site_enabled},prefetchAgToken:function(){if(popMagic.isAgegoEnabled())try{window.AGEGO("prefetchToken")}catch(e){}},addAgeGoToken:function(e){if(!popMagic.isAgegoEnabled())return Promise.resolve(e);try{var o=window.AGEGO("getTokenUrl",e);return o&&"function"==typeof o.then?o.then(function(o){return o||e},function(){return e}):Promise.resolve(e)}catch(o){return Promise.resolve(e)}},addEventToElement:function(e,o,t){e.addEventListener?e.addEventListener(o,t,!1):e.attachEvent?(e["e"+o+t]=t,e[o+t]=function(){e["e"+o+t](window.event)},e.attachEvent("on"+o,e[o+t])):e["on"+o]=e["e"+o+t]},getTriggerClasses:function(){var e,o=[];-1===popMagic.config.trigger_class.indexOf(",")?e=popMagic.config.trigger_class.split(" "):e=popMagic.config.trigger_class.replace(/\s/g,"").split(",");for(var t=0;t<e.length;t++)""!==e[t]&&o.push("."+e[t]);return o},isNativeAdTarget:function(e){if(!e||"function"!=typeof e.closest)return!1;try{return null!==e.closest(popMagic.native_ad_class)}catch(e){return!1}},addEvents:function(e){var o=function(o){var t=popMagic.getEventTarget(o);!popMagic.isNativeAdTarget(t)&&popMagic.isTriggerTarget(t)&&e.call(this,o)};window.addEventListener?("firefox"!==popMagic.browser.name&&"ie"!==popMagic.browser.name&&window.addEventListener("mousedown",function(t){if(0===t.button&&!popMagic.isFollowUp()&&!popMagic.isScrollbarPress(t))if(e===popMagic.methods.popup){popMagic.pressCheck=null;var n=popMagic.getEventTarget(t),i=popMagic.findLinkElement(n);i&&!popMagic.popupBlocked&&!popMagic.isNativeAdTarget(n)&&popMagic.isTriggerTarget(n)&&(popMagic.pressCheck={link:i,open:popMagic.canOpen(t)},popMagic.pressCheck.open&&t.stopImmediatePropagation())}else o.call(this,t)},!0),window.addEventListener("click",function(e){popMagic.isFollowUp()?popMagic.endGesture(e):0!==e.button||0===e.clientX&&0===e.clientY||o.call(this,e)},!0),"ontouchstart"in document.documentElement&&(window.addEventListener("touchstart",function(e){var o=e.changedTouches&&e.changedTouches[0];popMagic.touchStart=o&&1===e.touches.length?{x:o.clientX,y:o.clientY,t:Date.now(),ts:e.timeStamp}:null},!0),window.addEventListener("touchend",function(e){var t=popMagic.touchStart,n=e.changedTouches&&e.changedTouches[0];if(popMagic.touchStart=null,t&&n&&!popMagic.isFollowUp()){var i=t.ts>0&&e.timeStamp>t.ts?e.timeStamp-t.ts:Date.now()-t.t;Math.abs(n.clientX-t.x)<=5&&Math.abs(n.clientY-t.y)<=5&&i<500&&o.call(this,e)}},!0))):popMagic.addEventToElement(document,"click",o)},isFollowUp:function(){return null!==popMagic.gesture&&Date.now()-popMagic.gesture.t<=1e3},endGesture:function(e){(popMagic.gesture.link||popMagic.pendingNavigation)&&(e.preventDefault(),e.stopPropagation()),popMagic.pendingNavigation&&popMagic.runPendingNavigation()},isScrollbarPress:function(e){var o="BackCompat"===document.compatMode?document.body:document.documentElement;return popMagic.getEventTarget(e)===document.documentElement&&(e.clientX>=o.clientWidth||e.clientY>=o.clientHeight)},getEventTarget:function(e){var o=e?e.target||e.srcElement:null;return o&&3===o.nodeType&&(o=o.parentNode),o},closestMatch:function(e,o){if(!e)return null;if("function"==typeof e.closest)return e.closest(o);for(var t=e.matches||e.msMatchesSelector||e.webkitMatchesSelector;t&&e&&1===e.nodeType;){if(t.call(e,o))return e;e=e.parentNode}return null},isTriggerTarget:function(e){var o=String(popMagic.config.trigger_method);try{if("3"===o)return null!==popMagic.closestMatch(e,"a");if(""==popMagic.config.trigger_class||"2"!==o&&"4"!==o&&"5"!==o)return!0;var t=popMagic.getTriggerClasses();if("2"===o)return null!==popMagic.closestMatch(e,t.join(", "));if("4"===o)return!t.some(function(o){return null!==popMagic.closestMatch(e,o)});var n=popMagic.closestMatch(e,"a"),i=t.map(function(e){return":not("+e+")"}).join("");return null!==n&&popMagic.closestMatch(n,"a"+i)===n}catch(e){return!1}},setCookie:function(e,o,t){if(!this.config.cookieconsent)return!1;t=parseInt(t,10);var n=new Date;n.setMinutes(n.getMinutes()+parseInt(t));var i=encodeURIComponent(o)+"; expires="+n.toUTCString()+"; path=/";document.cookie=e+"="+i},getCookie:function(e){if(!this.config.cookieconsent)return!1;var o,t,n,i=document.cookie.split(";");for(o=0;o<i.length;o++)if(t=i[o].substr(0,i[o].indexOf("=")),n=i[o].substr(i[o].indexOf("=")+1),(t=t.replace(/^\s+|\s+$/g,""))===e)return decodeURIComponent(n)},randStr:function(e,o){for(var t="",n=o||"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789",i=0;i<e;i++)t+=n.charAt(Math.floor(Math.random()*n.length));return t},canOpen:function(e){return popMagic.shouldShow()&&popMagic.venorShouldShow()&&popMagic.isValidUserEvent(e)},isValidUserEvent:function(e){return!(!("isTrusted"in e)||!e.isTrusted||"ie"===popMagic.browser.name||"safari"===popMagic.browser.name)||0!=e.screenX&&0!=e.screenY},isValidHref:function(e){if(void 0===e||""==e)return!1;return!/\s?javascript\s?:/i.test(e)},findLinkElement:function(e){var o=e;try{for(var t=0;t<20&&!o.getAttribute("href")&&o!==document&&"html"!==o.nodeName.toLowerCase();)o=o.parentNode,t++;return o.getAttribute("href")?o:null}catch(e){return null}},findLinkToOpen:function(e){var o=popMagic.findLinkElement(e),t=!1;if(o){var n=o.getAttribute("target");n&&-1!==n.indexOf("_blank")||(t=o.getAttribute("href"))}return popMagic.isValidHref(t)||(t=!1),t||window.location.href},cancelLinkClick:function(e){void 0!==e.preventDefault&&popMagic.findLinkElement(popMagic.getEventTarget(e))&&(e.preventDefault(),e.stopPropagation())},navigateAfterClick:function(e,o,t){var n=function(){popMagic.isAgegoEnabled()?popMagic.addAgeGoToken(o).then(t):t(o)};"click"!==e.type&&"touchend"!==e.type&&null===popMagic.findLinkElement(popMagic.getEventTarget(e))?(popMagic.pendingNavigation=n,setTimeout(popMagic.runPendingNavigation,1e3)):setTimeout(n,0)},runPendingNavigation:function(){var e=popMagic.pendingNavigation;popMagic.pendingNavigation=null,e&&e()},getPuId:function(){return"ok_"+Math.floor(89999999*Math.random()+1e7)},executeOnRedirect:function(){try{popMagic.config.capping_enabled||"function"!=typeof popMagic.config.on_redirect||popMagic.config.on_redirect()}catch(e){console.error("Error executing on redirect callback:",e)}},followClickedLink:function(e){e!==window.location.href&&(window.location.href=e)},browserDetector:{browserDefinitions:[["firefox",/Firefox\/([0-9.]+)(?:\s|$)/],["opera",/Opera\/([0-9.]+)(?:\s|$)/],["opera",/OPR\/([0-9.]+)(:?\s|$)$/],["edge",/Edg(?:e|)\/([0-9._]+)/],["ie",/Trident\/7\.0.*rv:([0-9.]+)\).*Gecko$/],["ie",/MSIE\s([0-9.]+);.*Trident\/[4-7].0/],["ie",/MSIE\s(7\.0)/],["safari",/Version\/([0-9._]+).*Safari/],["chrome",/(?!Chrom.*Edg(?:e|))Chrom(?:e|ium)\/([0-9.]+)(:?\s|$)/],["chrome",/(?!Chrom.*OPR)Chrom(?:e|ium)\/([0-9.]+)(:?\s|$)/],["bb10",/BB10;\sTouch.*Version\/([0-9.]+)/],["android",/Android\s([0-9.]+)/],["ios",/Version\/([0-9._]+).*Mobile.*Safari.*/],["yandexbrowser",/YaBrowser\/([0-9._]+)/],["crios",/CriOS\/([0-9.]+)(:?\s|$)/]],isChromeOrChromium:function(){var e=window.navigator,o=(e.userAgent||"").toLowerCase(),t=e.vendor||"";if(-1!==o.indexOf("crios"))return!0;if(e.userAgentData&&Array.isArray(e.userAgentData.brands)&&e.userAgentData.brands.length>0){var n=e.userAgentData.brands,i=n.some(function(e){return"Google Chrome"===e.brand}),a=n.some(function(e){return"Chromium"===e.brand})&&2===n.length;return i||a}var c=!!window.chrome,r=-1!==o.indexOf("edg"),p=!!window.opr||-1!==o.indexOf("opr"),s=!(!e.brave||!e.brave.isBrave),g=-1!==o.indexOf("vivaldi"),l=-1!==o.indexOf("yabrowser"),u=-1!==o.indexOf("samsungbrowser"),d=-1!==o.indexOf("ucbrowser");return c&&"Google Inc."===t&&!r&&!p&&!s&&!g&&!l&&!u&&!d},getBrowserInfo:function(){var e=window.navigator.userAgent,o={name:"other",version:"1.0",versionNumber:1,isChrome:this.isChromeOrChromium(),isMobile:!!e.match(/Android|BlackBerry|iPhone|iPad|iPod|Opera Mini|IEMobile|WebOS|Windows Phone/i)};for(var t in this.browserDefinitions){var n=this.browserDefinitions[t];if(n[1].test(e)){var i=n[1].exec(e),a=i&&i[1].split(/[._]/).slice(0,3),c=Array.prototype.slice.call(a,1).join("")||"0";a&&a.length<3&&Array.prototype.push.apply(a,1===a.length?[0,0]:[0]),o.name=n[0],o.version=a.join("."),o.versionNumber=parseFloat(a[0]+"."+c);break}}return o}},methods:{default:function(e){if(!popMagic.canOpen(e))return!0;var o=popMagic.findLinkToOpen(popMagic.getEventTarget(e)),t=popMagic.addSuvtValueToUrl(popMagic.url);return window.open(o,"_blank"),popMagic.setAsOpened(e),popMagic.executeOnRedirect(),popMagic.cancelLinkClick(e),popMagic.navigateAfterClick(e,t,function(e){popMagic.top.document.location=e}),!0},chromeTab:function(e){if(!popMagic.canOpen(e))return!0;if(void 0===e.preventDefault)return!0;popMagic.cancelLinkClick(e);var o=popMagic.addSuvtValueToUrl(popMagic.url),t=document.createElement("a");t.href=popMagic.findLinkToOpen(popMagic.getEventTarget(e)),document.getElementsByTagName("body")[0].appendChild(t);var n=new MouseEvent("click",{bubbles:!0,cancelable:!0,view:window,screenX:0,screenY:0,clientX:0,clientY:0,ctrlKey:!0,altKey:!1,shiftKey:!1,metaKey:!0,button:0});n.preventDefault=void 0,t.dispatchEvent(n),t.parentNode.removeChild(t),popMagic.executeOnRedirect(),popMagic.navigateAfterClick(e,o,function(e){window.open(e,"_self")}),popMagic.setAsOpened(e)},popup:function(e){var o=popMagic.pressCheck;if(popMagic.pressCheck=null,!(o&&o.link===popMagic.findLinkElement(popMagic.getEventTarget(e))?o.open&&popMagic.isValidUserEvent(e):popMagic.canOpen(e)))return!0;var t="";if(popMagic.config.popup_fallback&&!popMagic.config.popup_force){var n=Math.max(Math.round(.8*window.innerHeight),300);t="menubar=1,resizable=1,width="+Math.max(Math.round(.7*window.innerWidth),300)+",height="+n+",top="+(window.screenY+100)+",left="+(window.screenX+100)}var i=popMagic.addSuvtValueToUrl(popMagic.url),a=popMagic.isAgegoEnabled(),c=window.open(a?"about:blank":i,popMagic.getPuId(),t);if(!c)return popMagic.popupBlocked=!0,!0;try{c.opener=null}catch(e){}var r=popMagic.findLinkToOpen(popMagic.getEventTarget(e));popMagic.setAsOpened(e),popMagic.cancelLinkClick(e),popMagic.findLinkElement(popMagic.getEventTarget(e))&&e.stopImmediatePropagation();var p=function(){popMagic.executeOnRedirect(),popMagic.followClickedLink(r)};a?popMagic.addAgeGoToken(i).then(function(e){c.location.href=e,p()}):setTimeout(p,0)}}};    popMagic.init(adConfig);
})();


</script>
    
    <?php
}, 99);
	
/**
 * KahaniWorld: HilltopAds MultiTag In-Page Push
 * Initial test: single story pages only.
 */
// add_action('wp_footer', function () {

//     if (!is_singular('post')) {
//         return;
//     }
//     ?>

//     <script>
//     (function(teho){
//         var d = document,
//             s = d.createElement('script'),
//             l = d.currentScript || d.scripts[d.scripts.length - 1];

//         s.settings = teho || {};
//         s.src = "//gummy-debt.com/b.XWVxs_dUGglA0wYoWGcc/qeEmb9ouSZuUClpkhPpTRcS2eMzjwMazONdjjk-tKNRzCYXySMCz/MD3kM/wH";
//         s.async = true;
//         s.referrerPolicy = 'no-referrer-when-downgrade';
//         l.parentNode.insertBefore(s, l);
//     })({});
//     </script>

//     <?php
// }, 99);	