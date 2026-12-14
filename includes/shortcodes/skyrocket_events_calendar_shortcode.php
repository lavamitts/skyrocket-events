<?php
/**
 * Shortcodes and calendar rendering logic.
 */

defined('ABSPATH') || exit;

/**
 * Build the event link URL, omitting the occurrence query argument for single events.
 */
function skyrocket_events_item_url(WP_Post $event, string $occurrence_date, string $frequency): string
{
    $permalink = get_permalink($event);
    if (!is_string($permalink) || $permalink === '') {
        return '';
    }

    if ($frequency === 'none') {
        return $permalink;
    }

    return add_query_arg('occurrence', $occurrence_date, $permalink);
}

/**
 * Render calendar or event list.
 *
 * Usage: [skyrocket_calendar] or [pavilion_calendar]
 * Optional: [skyrocket_calendar month="2026-01" mode="compact"]
 */
function skyrocket_events_calendar_shortcode($atts): string
{
    // Settings variables.
    $settings = function_exists('skyrocket_events_get_calendar_settings')
        ? skyrocket_events_get_calendar_settings()
        : [
            'show_month_grid' => true,
            'show_month_list' => true,
            'show_rolling_list' => true,
            'show_day_view' => true,
            'show_excerpt_list_view' => false,
            'show_day_badge' => true,
            'show_all_day_indicator' => true,
        ];


    $show_rolling_list = $settings['show_rolling_list'] ?? true;
    $rolling_list_days = isset($settings['rolling_list_days']) ? (int) $settings['rolling_list_days'] : 56;

    $show_all_day_indicator = $settings['show_all_day_indicator'] ?? true;

    $enabled_views = [];
    if ($settings['show_month_grid']) {
        $enabled_views[] = 'grid';
    }
    if ($settings['show_month_list']) {
        $enabled_views[] = 'list';
    }
    if ($show_rolling_list) {
        $enabled_views[] = 'rolling-list';
    }
    if ($settings['show_day_view']) {
        $enabled_views[] = 'day';
    }

    // Fallback safeguard so at least one view is always available.
    if (empty($enabled_views)) {
        $enabled_views = ['grid'];
    }

    // Default view precedence: Month Grid -> Month List -> Rolling List -> Day.
    if ($settings['show_month_grid']) {
        $default_view = 'grid';
    } elseif ($settings['show_month_list']) {
        $default_view = 'list';
    } elseif ($show_rolling_list) {
        $default_view = 'rolling-list';
    } else {
        $default_view = 'day';
    }

    $show_views_bar = count($enabled_views) > 1;

    $site = skyrocket_get_site_details();
    $slug = "skyrocket-events-" . $site['slug'];

    $PREVIOUS_ARROW = "&#9664;";
    $NEXT_ARROW = "&#9658;";

    $atts = shortcode_atts(
        [
            'month' => '',
            'mode' => '',
        ],
        $atts,
        'skyrocket_calendar'
    );

    $is_compact = ($atts['mode'] === 'compact');

    $timezone = wp_timezone();
    $today = new DateTimeImmutable('today', $timezone);
    $now = new DateTimeImmutable('now', $timezone);

    if ($is_compact) {
        $view = 'list';
    } else {
        $requested_view = isset($_GET['skyrocket_view'])
            ? sanitize_key(wp_unslash($_GET['skyrocket_view']))
            : '';

        if (!in_array($requested_view, $enabled_views, true)) {
            $view = $default_view;
        } else {
            $view = $requested_view;
        }
    }

    $requested_month = isset($_GET['skyrocket_month'])
        ? sanitize_text_field(
            wp_unslash($_GET['skyrocket_month'])
        )
        : $atts['month'];

    if (
        !preg_match(
            '/^\d{4}-(0[1-9]|1[0-2])$/',
            $requested_month
        )
    ) {
        $requested_month = $today->format('Y-m');
    }

    $requested_date = isset($_GET['skyrocket_date'])
        ? sanitize_text_field(wp_unslash($_GET['skyrocket_date']))
        : $today->format('Y-m-d');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $requested_date)) {
        $requested_date = $today->format('Y-m-d');
    }

    $day_target = DateTimeImmutable::createFromFormat('!Y-m-d', $requested_date, $timezone);
    if (!$day_target) {
        $day_target = $today;
    }

    $rolling_end_dt = $now->modify('+' . $rolling_list_days . ' days')->setTime(23, 59, 59);

    if ($view === 'day' && !$is_compact) {
        $first = $day_target;
        $last = $day_target;
        $range_start_date = $first;
        $range_end_date = $last;
        $range_end_datetime = $last->setTime(23, 59, 59);
    } elseif ($view === 'rolling-list' && !$is_compact) {
        $first = $today->modify('first day of this month');
        $last = $first->modify('last day of this month');
        $range_start_date = $now->setTime(0, 0, 0);
        $range_end_date = $rolling_end_dt->setTime(0, 0, 0);
        $range_end_datetime = $rolling_end_dt;
    } else {
        $first = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $requested_month . '-01',
            $timezone
        );

        if (!$first) {
            $first = $today->modify('first day of this month');
        }

        $last = $first->modify('last day of this month');
        $range_start_date = $first;
        $range_end_date = $last;
        $range_end_datetime = $last->setTime(23, 59, 59);
    }

    $range_start_key = $range_start_date->format('Y-m-d');
    $range_end_key = $range_end_date->format('Y-m-d');

    $events = get_posts([
        'post_type' => 'pavilion_event',
        'post_status' => 'publish',
        'posts_per_page' => -1,
        'orderby' => 'title',
        'order' => 'ASC',
        'no_found_rows' => true,
    ]);

    $days = [];

    foreach ($events as $event) {
        $is_all_day = get_post_meta($event->ID, '_pavilion_all_day', true) === '1';
        $raw_click_through = get_post_meta($event->ID, '_pavilion_click_through', true);
        $allow_click_through = ($raw_click_through === '' || $raw_click_through === false)
            ? true
            : ($raw_click_through === '1');

        $term_slugs = wp_get_post_terms($event->ID, 'pavilion_event_category', ['fields' => 'slugs']);
        $category_classes = '';
        if (is_array($term_slugs) && !empty($term_slugs)) {
            $sanitised_slugs = array_filter(array_map(
                static function ($term_slug): string {
                    return is_string($term_slug) ? sanitize_html_class($term_slug) : '';
                },
                $term_slugs
            ));
            $category_classes = implode(' ', array_unique($sanitised_slugs));
        }

        $start_value = get_post_meta(
            $event->ID,
            '_pavilion_start',
            true
        );

        $end_value = get_post_meta(
            $event->ID,
            '_pavilion_end',
            true
        );

        if (
            !skyrocket_events_valid_datetime($end_value)
        ) {
            continue;
        }

        $frequency = get_post_meta(
            $event->ID,
            '_pavilion_frequency',
            true
        ) ?: 'none';

        if ($frequency !== 'monthly_nth' && !skyrocket_events_valid_datetime($start_value)) {
            continue;
        }

        $original_start = $start_value ? DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i',
            $start_value,
            $timezone
        ) : null;

        $original_end = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i',
            $end_value,
            $timezone
        );

        if (!$original_end) {
            continue;
        }

        // Calculate correct duration. For monthly_nth, start_value provides the time component
        // and end_value provides the end time component on the base date.
        $duration = 3600;
        if ($original_start && $original_end > $original_start) {
            $duration = $original_end->getTimestamp() - $original_start->getTimestamp();
        } elseif ($frequency === 'monthly_nth' && $start_value) {
            // Fallback calculation for monthly_nth if original_start object wasn't built yet.
            $temp_start_time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $start_value, $timezone);
            $temp_end_time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $end_value, $timezone);
            if ($temp_start_time && $temp_end_time && $temp_end_time > $temp_start_time) {
                $duration = $temp_end_time->getTimestamp() - $temp_start_time->getTimestamp();
            }
        }

        $until_value = get_post_meta(
            $event->ID,
            '_pavilion_until',
            true
        );

        $exceptions = get_post_meta(
            $event->ID,
            '_pavilion_exceptions',
            true
        );

        if (!is_array($exceptions)) {
            $exceptions = [];
        }

        $until = $until_value
            ? DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $until_value,
                $timezone
            )
            : null;

        if ($frequency === 'monthly_nth') {
            $nth_week = (int) (get_post_meta($event->ID, '_pavilion_nth_week', true) ?: 1);
            $nth_weekday = (int) (get_post_meta($event->ID, '_pavilion_nth_weekday', true) ?: 2);
            $start_time_str = $start_value ? (DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $start_value, $timezone)?->format('H:i') ?: '09:00') : '09:00';

            $sequence_start = $start_value ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $start_value, $timezone) : null;
            $sequence_start_date = $sequence_start ? $sequence_start->setTime(0, 0) : null;

            // Loop through each month present in the view range.
            $iter_month = $range_start_date->modify('first day of this month');
            $last_iter_month = $range_end_date->modify('first day of this month');
            while ($iter_month <= $last_iter_month) {
                $ym_str = $iter_month->format('Y-m');
                $target_date_str = skyrocket_get_nth_occurrence_date($ym_str, $nth_weekday, $nth_week, $timezone);

                if ($target_date_str) {
                    $occurrence_date = DateTimeImmutable::createFromFormat('!Y-m-d', $target_date_str, $timezone);
                    if ($occurrence_date && $occurrence_date >= $range_start_date && $occurrence_date <= $range_end_date) {
                        if ($sequence_start_date && $occurrence_date < $sequence_start_date) {
                            $iter_month = $iter_month->modify('+1 month');
                            continue;
                        }
                        if (!$until || $occurrence_date <= $until) {
                            $original_date_key = $occurrence_date->format('Y-m-d');
                            $exception = $exceptions[$original_date_key] ?? null;

                            // Handle exception logic.
                            if (is_array($exception)) {
                                $action = $exception['action'] ?? '';
                                if ($action === 'cancel') {
                                    $iter_month = $iter_month->modify('+1 month');
                                    continue;
                                }
                                if ($action === 'move') {
                                    $new_start = $exception['start'] ?? '';
                                    $new_end = $exception['end'] ?? '';
                                    if (is_string($new_start) && is_string($new_end) && skyrocket_events_valid_datetime($new_start) && skyrocket_events_valid_datetime($new_end)) {
                                        $moved_start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $new_start, $timezone);
                                        $moved_end = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $new_end, $timezone);
                                        if ($moved_start && $moved_end && $moved_end > $moved_start && $moved_start >= $range_start_date && $moved_start <= $range_end_datetime) {
                                            $moved_date_key = $moved_start->format('Y-m-d');
                                            $days[$moved_date_key][] = [
                                                'post_id' => $event->ID,
                                                'title' => get_the_title($event),
                                                'url' => skyrocket_events_item_url($event, $moved_date_key, $frequency),
                                                'start' => $moved_start,
                                                'end' => $moved_end,
                                                'all_day' => $is_all_day,
                                                'click_through' => $allow_click_through,
                                                'category_classes' => $category_classes,
                                            ];
                                        }
                                    }
                                    $iter_month = $iter_month->modify('+1 month');
                                    continue;
                                }
                            }

                            $occurrence_start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $target_date_str . 'T' . $start_time_str, $timezone);
                            if ($occurrence_start) {
                                $occurrence_end = $occurrence_start->modify('+' . $duration . ' seconds');
                                $days[$original_date_key][] = [
                                    'post_id' => $event->ID,
                                    'title' => get_the_title($event),
                                    'url' => skyrocket_events_item_url($event, $original_date_key, $frequency),
                                    'start' => $occurrence_start,
                                    'end' => $occurrence_end,
                                    'all_day' => $is_all_day,
                                    'click_through' => $allow_click_through,
                                    'category_classes' => $category_classes,
                                ];
                            }
                        }
                    }
                }
                $iter_month = $iter_month->modify('+1 month');
            }

            // Check for moved exceptions falling into this range whose original dates might be outside.
            foreach ($exceptions as $exception_date => $exception) {
                if (!is_array($exception) || ($exception['action'] ?? '') !== 'move') {
                    continue;
                }
                $new_start = $exception['start'] ?? '';
                $new_end = $exception['end'] ?? '';
                if (!is_string($new_start) || !is_string($new_end) || !skyrocket_events_valid_datetime($new_start) || !skyrocket_events_valid_datetime($new_end)) {
                    continue;
                }
                $moved_start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $new_start, $timezone);
                $moved_end = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $new_end, $timezone);
                if (!$moved_start || !$moved_end || $moved_end <= $moved_start || $moved_start < $range_start_date || $moved_start > $range_end_datetime) {
                    continue;
                }
                $moved_date_key = $moved_start->format('Y-m-d');
                $already_added = false;
                foreach ($days[$moved_date_key] ?? [] as $existing_item) {
                    if ($existing_item['title'] === get_the_title($event) && $existing_item['start'] == $moved_start) {
                        $already_added = true;
                        break;
                    }
                }
                if (!$already_added) {
                    $days[$moved_date_key][] = [
                        'post_id' => $event->ID,
                        'title' => get_the_title($event),
                        'url' => skyrocket_events_item_url($event, $moved_date_key, $frequency),
                        'start' => $moved_start,
                        'end' => $moved_end,
                        'all_day' => $is_all_day,
                        'click_through' => $allow_click_through,
                        'category_classes' => $category_classes,
                    ];
                }
            }

            continue;
        }

        // Standard frequencies loop.
        for (
            $date = $range_start_date;
            $date <= $range_end_date;
            $date = $date->modify('+1 day')
        ) {
            if ($date < $original_start->setTime(0, 0)) {
                continue;
            }

            if ($until && $date > $until) {
                continue;
            }

            $day_difference = (int) $original_start
                ->setTime(0, 0)
                ->diff($date)
                ->format('%a');

            $matches = false;

            switch ($frequency) {
                case 'weekly':
                    $matches = $day_difference % 7 === 0;
                    break;

                case 'fortnightly':
                    $matches = $day_difference % 14 === 0;
                    break;

                case 'monthly':
                    $matches = $date->format('d')
                        === $original_start->format('d');
                    break;

                case 'yearly':
                    $orig_md = $original_start->format('m-d');
                    $target_md = $orig_md;

                    if ($orig_md === '02-29' && !checkdate(2, 29, (int) $date->format('Y'))) {
                        $target_md = '02-28';
                    }

                    $matches = $date->format('m-d') === $target_md;
                    break;


                case 'none':
                default:
                    $matches = $date->format('Y-m-d')
                        === $original_start->format('Y-m-d');
                    break;
            }

            if (!$matches) {
                continue;
            }

            $original_date_key = $date->format('Y-m-d');
            $exception = $exceptions[$original_date_key] ?? null;

            if (is_array($exception)) {
                $action = $exception['action'] ?? '';

                if ($action === 'cancel') {
                    continue;
                }

                if ($action === 'move') {
                    $new_start = $exception['start'] ?? '';
                    $new_end = $exception['end'] ?? '';

                    if (
                        !is_string($new_start)
                        || !is_string($new_end)
                        || !skyrocket_events_valid_datetime($new_start)
                        || !skyrocket_events_valid_datetime($new_end)
                    ) {
                        continue;
                    }

                    $moved_start = DateTimeImmutable::createFromFormat(
                        '!Y-m-d\TH:i',
                        $new_start,
                        $timezone
                    );

                    $moved_end = DateTimeImmutable::createFromFormat(
                        '!Y-m-d\TH:i',
                        $new_end,
                        $timezone
                    );

                    if (
                        !$moved_start
                        || !$moved_end
                        || $moved_end <= $moved_start
                    ) {
                        continue;
                    }

                    if (
                        $moved_start >= $range_start_date
                        && $moved_start <= $range_end_datetime
                    ) {
                        $moved_date_key = $moved_start->format('Y-m-d');

                        $days[$moved_date_key][] = [
                            'post_id' => $event->ID,
                            'title' => get_the_title($event),
                            'url' => skyrocket_events_item_url($event, $moved_date_key, $frequency),
                            'start' => $moved_start,
                            'end' => $moved_end,
                            'all_day' => $is_all_day,
                            'click_through' => $allow_click_through,
                            'category_classes' => $category_classes,
                        ];
                    }

                    continue;
                }
            }

            $occurrence_start = $date->setTime(
                (int) $original_start->format('H'),
                (int) $original_start->format('i')
            );

            $occurrence_end = $occurrence_start->modify(
                '+' . $duration . ' seconds'
            );

            $days[$original_date_key][] = [
                'post_id' => $event->ID,
                'title' => get_the_title($event),
                'url' => skyrocket_events_item_url($event, $original_date_key, $frequency),
                'start' => $occurrence_start,
                'end' => $occurrence_end,
                'all_day' => $is_all_day,
                'click_through' => $allow_click_through,
                'category_classes' => $category_classes,
            ];
        }

        foreach ($exceptions as $exception_date => $exception) {
            if (
                !is_array($exception)
                || ($exception['action'] ?? '') !== 'move'
                || !is_string($exception_date)
                || (
                    $exception_date >= $range_start_key
                    && $exception_date <= $range_end_key
                )
            ) {
                continue;
            }

            $new_start = $exception['start'] ?? '';
            $new_end = $exception['end'] ?? '';

            if (
                !is_string($new_start)
                || !is_string($new_end)
                || !skyrocket_events_valid_datetime($new_start)
                || !skyrocket_events_valid_datetime($new_end)
            ) {
                continue;
            }

            $moved_start = DateTimeImmutable::createFromFormat(
                '!Y-m-d\TH:i',
                $new_start,
                $timezone
            );

            $moved_end = DateTimeImmutable::createFromFormat(
                '!Y-m-d\TH:i',
                $new_end,
                $timezone
            );

            if (
                !$moved_start
                || !$moved_end
                || $moved_end <= $moved_start
                || $moved_start < $range_start_date
                || $moved_start > $range_end_datetime
            ) {
                continue;
            }

            $moved_date_key = $moved_start->format('Y-m-d');

            $days[$moved_date_key][] = [
                'post_id' => $event->ID,
                'title' => get_the_title($event),
                'url' => skyrocket_events_item_url($event, $moved_date_key, $frequency),
                'start' => $moved_start,
                'end' => $moved_end,
                'all_day' => $is_all_day,
                'click_through' => $allow_click_through,
                'category_classes' => $category_classes,
            ];
        }
    }

    // For rolling-list, keep only non-past events up to NOW + rolling_list_days.
    if ($view === 'rolling-list' && !$is_compact) {
        foreach ($days as $date_key => &$day_events) {
            $day_events = array_values(array_filter(
                $day_events,
                static function (array $item) use ($now, $rolling_end_dt): bool {
                    return $item['end'] >= $now && $item['start'] <= $rolling_end_dt;
                }
            ));
            if (empty($day_events)) {
                unset($days[$date_key]);
            }
        }
        unset($day_events);
    }

    // Show all-day events first on each day, then sort by start time.
    foreach ($days as &$day_events) {
        usort(
            $day_events,
            static function (array $a, array $b): int {
                $a_all_day = !empty($a['all_day']) ? 0 : 1;
                $b_all_day = !empty($b['all_day']) ? 0 : 1;
                if ($a_all_day !== $b_all_day) {
                    return $a_all_day <=> $b_all_day;
                }
                return $a['start'] <=> $b['start'];
            }
        );
    }
    unset($day_events);

    ksort($days);

    $base_url = remove_query_arg(['skyrocket_month', 'skyrocket_date', 'skyrocket_view']);
    $grid_url = add_query_arg(['skyrocket_view' => 'grid', 'skyrocket_month' => $first->format('Y-m')], $base_url);
    $list_url = add_query_arg(['skyrocket_view' => 'list', 'skyrocket_month' => $first->format('Y-m')], $base_url);
    $rolling_list_url = add_query_arg(['skyrocket_view' => 'rolling-list'], $base_url);
    $day_url = add_query_arg(['skyrocket_view' => 'day', 'skyrocket_date' => $today->format('Y-m-d')], $base_url);

    if ($view === 'day' && !$is_compact) {
        $previous_url = add_query_arg([
            'skyrocket_view' => 'day',
            'skyrocket_date' => $first->modify('-1 day')->format('Y-m-d'),
        ], $base_url);

        $next_url = add_query_arg([
            'skyrocket_view' => 'day',
            'skyrocket_date' => $first->modify('+1 day')->format('Y-m-d'),
        ], $base_url);
    } else {
        $previous_url = add_query_arg([
            'skyrocket_view' => $view,
            'skyrocket_month' => $first->modify('-1 month')->format('Y-m'),
        ], $base_url);

        $next_url = add_query_arg([
            'skyrocket_view' => $view,
            'skyrocket_month' => $first->modify('+1 month')->format('Y-m'),
        ], $base_url);
    }

    ob_start();
    ?>

    <?php if (!$is_compact && !isset($_GET['skyrocket_view']) && $settings['show_month_list']): ?>
        <script>
            if (window.innerWidth <= 689) {
                const url = new URL(window.location.href);
                url.searchParams.set('skyrocket_view', 'list');
                window.location.replace(url.toString());
            }
        </script>
    <?php endif; ?>

    <div
        class="skyrocket-calendar <?= $slug ?>  skyrocket-calendar--<?php echo esc_attr($view); ?><?php echo $is_compact ? ' skyrocket-calendar--compact' : ''; ?>">
        <?php if (!$is_compact && $show_views_bar): ?>
            <div class="skyrocket-calendar__views" role="tablist">
                <?php if ($settings['show_month_grid']): ?>
                    <a id="month-grid-button" href="<?php echo esc_url($grid_url); ?>"
                        class="button <?php echo $view === 'grid' ? 'button-primary' : ''; ?>">Month view</a>
                <?php endif; ?>
                <?php if ($settings['show_month_list']): ?>
                    <a id="month-list-button" href="<?php echo esc_url($list_url); ?>"
                        class="button <?php echo $view === 'list' ? 'button-primary' : ''; ?>">List view</a>
                <?php endif; ?>
                <?php if ($show_rolling_list): ?>
                    <a id="rolling-list-button" href="<?php echo esc_url($rolling_list_url); ?>"
                        class="button <?php echo $view === 'rolling-list' ? 'button-primary' : ''; ?>">Rolling list</a>
                <?php endif; ?>
                <?php if ($settings['show_day_view']): ?>
                    <a id="day-list-button" href="<?php echo esc_url($day_url); ?>"
                        class="button <?php echo $view === 'day' ? 'button-primary' : ''; ?>">Daily view</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($view === 'day' && !$is_compact): ?>
            <div class="skyrocket-calendar__nav">
                <a href="<?php echo esc_url($previous_url); ?>" aria-label="Previous day" class="previous-day"><?= $PREVIOUS_ARROW ?> Previous
                    day</a>
                <strong>
                    <?php echo esc_html($first->format('l, j F Y')); ?>
                </strong>
                <a href="<?php echo esc_url($next_url); ?>" aria-label="Next day" class="next-day">Next day <?= $NEXT_ARROW ?></a>
            </div>

            <div class="skyrocket-calendar__day-view" style="margin-top: 1.5em;">
                <?php $day_key = $first->format('Y-m-d'); ?>
                <?php if (empty($days[$day_key])): ?>
                    <p>No events scheduled for this day.</p>
                <?php else: ?>
                    <h2>Events scheduled for <?php echo esc_html($first->format('l, j F Y')); ?></h2>
                    <ul class="skyrocket-calendar__list list-view">
                        <?php foreach ($days[$day_key] as $item): ?>
                            <?php
                            $time_label = !empty($item['all_day'])
                                ? 'All day'
                                : $item['start']->format('H:i') . ' - ' . $item['end']->format('H:i');

                            $time_indicator_class = get_time_indicator_class($time_label, $show_all_day_indicator);

                            $can_click = ($item['click_through'] ?? true) === true;
                            $li_class = $item['category_classes'] ?? '';
                            ?>
                            <li<?php echo $li_class !== '' ? ' class="' . esc_attr($li_class) . '"' : ''; ?>>
                                <?php $is_event_private = is_event_private($item['title']); ?>
                                <?php if ($is_event_private) { ?>
                                    <strong class="<? echo ($time_indicator_class) ?>">
                                        <?php echo esc_html($time_label); ?>
                                    </strong>
                                    <span class="private-event"><?php echo esc_html($item['title']); ?></span>
                                <?php } elseif ($can_click) { ?>
                                    <a href="<?php echo esc_url($item['url']); ?>" style="text-decoration: none; color: inherit;">
                                        <strong class="<? echo ($time_indicator_class) ?>">
                                            <?php echo esc_html($time_label); ?>
                                        </strong>
                                        <?php echo esc_html($item['title']); ?>
                                    </a>
                                <?php } else { ?>
                                    <strong>
                                        <?php echo esc_html($time_label); ?>
                                    </strong>:
                                    <span><?php echo esc_html($item['title']); ?></span>
                                <?php } ?>

                                <?php
                                if (!empty($settings['show_excerpt_list_view']) && !empty($item['post_id'])) {
                                    $raw_excerpt = (string) get_post_field('post_excerpt', (int) $item['post_id']);
                                    if (trim($raw_excerpt) !== '') {
                                        echo '<div class="skyrocket-event-excerpt" style="margin-top: 0.25em; font-size: 0.9em; opacity: 0.85;">' . esc_html($raw_excerpt) . '</div>';
                                    }
                                }
                                ?>
                                </li>
                            <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

        <?php elseif ($view === 'rolling-list' && !$is_compact): ?>
            <div class="skyrocket-calendar__list-view skyrocket-calendar__rolling-list-view" style="margin-top: 1.5em;">
                <?php
                $day_group_class = ($settings['show_day_badge'] === true) ? 'skyrocket-calendar__list-group' : 'skyrocket-calendar__list-group-plain';
                $current_month_year = '';
                ?>
                <?php if (empty($days)): ?>
                    <p>No upcoming events scheduled in the next <?php echo esc_html((string) $rolling_list_days); ?> days.</p>
                <?php else: ?>
                    <?php foreach ($days as $date_key => $day_events): ?>
                        <?php
                        $day_dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date_key, $timezone);
                        $month_year_label = $day_dt ? $day_dt->format('F Y') : '';
                        if ($month_year_label !== '' && $month_year_label !== $current_month_year) {
                            $current_month_year = $month_year_label;
                            echo '<h3>' . esc_html($current_month_year) . '</h3>';
                        }

                        $is_today = $day_dt instanceof DateTimeImmutable
                            && $day_dt->format('Y-m-d') === $now->format('Y-m-d');
                        $day = $day_dt ? $day_dt->format('D') : '';
                        $number = $day_dt ? $day_dt->format('j') : '';
                        $month = $day_dt ? $day_dt->format('M') : '';
                        ?>
                        <div class="<?= $day_group_class ?>">
                            <?php
                            if (isset($settings['show_day_badge']) && $settings['show_day_badge'] === true) {
                                ?>
                                <div class="skyrocket-calendar__list-group_day_graphical_device<?php echo $is_today ? ' sclgddd-today' : ''; ?>">
                                    <div class="sclgddd-month"><?= $month ?></div>
                                    <div class="sclgddd-number-day">
                                        <div class="sclgddd-number"><?= $number ?></div>
                                        <div class="sclgddd-day"><?= $day ?></div>
                                    </div>
                                </div>
                                <?php
                            }
                            ?>
                            <div>
                                <h4>
                                    <?php echo esc_html($day_dt ? $day_dt->format('l, j F Y') : $date_key); ?>
                                </h4>

                                <ul class="list-view" data-date="<?php echo esc_attr($day_dt ? $day_dt->format('Y-m-d') : $date_key); ?>">
                                    <?php foreach ($day_events as $item): ?>
                                        <?php
                                        $time_label = !empty($item['all_day'])
                                            ? 'All day'
                                            : $item['start']->format('H:i') . ' - ' . $item['end']->format('H:i');
                                        $time_indicator_class = get_time_indicator_class($time_label, $show_all_day_indicator);
                                        $can_click = ($item['click_through'] ?? true) === true;
                                        $li_class = $item['category_classes'] ?? '';
                                        ?>
                                        <li<?php echo $li_class !== '' ? ' class="' . esc_attr($li_class) . '"' : ''; ?>>
                                            <?php $is_event_private = is_event_private($item['title']); ?>
                                            <?php if ($is_event_private): ?>
                                                <strong class="<? echo ($time_indicator_class) ?>">
                                                    <?php echo esc_html($time_label); ?>
                                                </strong>
                                                <span class="private-event">
                                                    <?php echo esc_html($item['title']); ?>
                                                </span>
                                            <?php elseif ($can_click): ?>
                                                <a href="<?php echo esc_url($item['url']); ?>" style="text-decoration: none; color: inherit;">
                                                    <strong class="list-view-time <? echo ($time_indicator_class) ?>">
                                                        <?php echo esc_html($time_label); ?>
                                                    </strong>
                                                    <span>
                                                        <?php echo esc_html($item['title']); ?>
                                                    </span>
                                                </a>
                                            <?php else: ?>
                                                <strong class="list-view-time <? echo ($time_indicator_class) ?>">
                                                    <?php echo esc_html($time_label); ?>
                                                </strong>
                                                <span>
                                                    <?php echo esc_html($item['title']); ?>
                                                </span>
                                            <?php endif; ?>

                                            <?php
                                            if (!empty($settings['show_excerpt_list_view']) && !empty($item['post_id'])) {
                                                $raw_excerpt = (string) get_post_field('post_excerpt', (int) $item['post_id']);
                                                if (trim($raw_excerpt) !== '') {
                                                    echo '<div class="skyrocket-event-excerpt" style="margin-top: 0.25em; font-size: 0.9em; opacity: 0.85;">' . esc_html($raw_excerpt) . '</div>';
                                                }
                                            }
                                            ?>
                                            </li>
                                        <?php endforeach; ?>
                                </ul>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

        <?php elseif ($view === 'list'): ?>
            <div class="skyrocket-calendar__nav">
                <a href="<?php echo esc_url($previous_url); ?>" aria-label="Previous month" class="previous-month"><?= $PREVIOUS_ARROW ?> Previous month</a>
                <strong>
                    <?php echo esc_html($first->format('F Y')); ?>
                </strong>
                <a href="<?php echo esc_url($next_url); ?>" aria-label="Next month" class="next-month">Next month <?= $NEXT_ARROW ?></a>
            </div>

            <div class="skyrocket-calendar__list-view" style="margin-top: 1.5em;">
                <?php
                // Work out whether to show the day badge
                $day_group_class = ($settings['show_day_badge'] === true) ? 'skyrocket-calendar__list-group' : 'skyrocket-calendar__list-group-plain';

                $today_string = $today->format('Y-m-d');
                if ($is_compact) {
                    $today_string = $today->format('Y-m-d');
                    $limit_string = $today->modify('+6 days')->format('Y-m-d');

                    $days = array_filter($days, static function ($date_key) use ($today_string, $limit_string) {
                        return $date_key >= $today_string && $date_key <= $limit_string;
                    }, ARRAY_FILTER_USE_KEY);
                }
                ?>
                <?php if (empty($days)): ?>
                    <p>No upcoming events scheduled for this month.</p>
                <?php else: ?>
                    <?php foreach ($days as $date_key => $day_events): ?>
                        <?php
                        $day_dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date_key, $timezone);
                        $now_dt = new DateTimeImmutable('now', $timezone);
                        $is_today = $day_dt instanceof DateTimeImmutable
                            && $day_dt->format('Y-m-d') === $now_dt->format('Y-m-d');
                        $day = $day_dt ? $day_dt->format('D') : '';
                        $number = $day_dt ? $day_dt->format('j') : '';
                        $month = $day_dt ? $day_dt->format('M') : '';
                        ?>
                        <!-- <div class="skyrocket-calendar__list-group"> -->
                        <div class="<?= $day_group_class ?>">
                            <?php
                            if (isset($settings['show_day_badge']) && $settings['show_day_badge'] === true) {
                                ?>
                                <div class="skyrocket-calendar__list-group_day_graphical_device<?php echo $is_today ? ' sclgddd-today' : ''; ?>">
                                    <div class="sclgddd-month"><?= $month ?></div>
                                    <div class="sclgddd-number-day">
                                        <div class="sclgddd-number"><?= $number ?></div>
                                        <div class="sclgddd-day"><?= $day ?></div>
                                    </div>
                                </div>
                                <?php
                            }
                            ?>
                            <div>
                                <h4>
                                    <?php echo esc_html($day_dt ? $day_dt->format('l, j F Y') : $date_key); ?>
                                </h4>

                                <ul class="list-view" data-date="<?php echo esc_attr($day_dt ? $day_dt->format('Y-m-d') : $date_key); ?>">
                                    <?php foreach ($day_events as $item): ?>
                                        <?php
                                        $time_label = !empty($item['all_day'])
                                            ? 'All day'
                                            : $item['start']->format('H:i') . ' - ' . $item['end']->format('H:i');
                                        $time_indicator_class = get_time_indicator_class($time_label, $show_all_day_indicator);
                                        $can_click = ($item['click_through'] ?? true) === true;
                                        $li_class = $item['category_classes'] ?? '';
                                        ?>
                                        <li<?php echo $li_class !== '' ? ' class="' . esc_attr($li_class) . '"' : ''; ?>>
                                            <?php $is_event_private = is_event_private($item['title']); ?>
                                            <?php if ($is_event_private): ?>
                                                <strong class="<? echo ($time_indicator_class) ?>">
                                                    <?php echo esc_html($time_label); ?>
                                                </strong>
                                                <span class="private-event">
                                                    <?php echo esc_html($item['title']); ?>
                                                </span>
                                            <?php elseif ($can_click): ?>
                                                <a href="<?php echo esc_url($item['url']); ?>" style="text-decoration: none; color: inherit;">
                                                    <strong class="list-view-time <? echo ($time_indicator_class) ?>">
                                                        <?php echo esc_html($time_label); ?>
                                                    </strong>
                                                    <span>
                                                        <?php echo esc_html($item['title']); ?>
                                                    </span>
                                                </a>
                                            <?php else: ?>
                                                <strong class="list-view-time <? echo ($time_indicator_class) ?>">
                                                    <?php echo esc_html($time_label); ?>
                                                </strong>
                                                <span>
                                                    <?php echo esc_html($item['title']); ?>
                                                </span>
                                            <?php endif; ?>

                                            <?php
                                            if (!empty($settings['show_excerpt_list_view']) && !empty($item['post_id'])) {
                                                $raw_excerpt = (string) get_post_field('post_excerpt', (int) $item['post_id']);
                                                if (trim($raw_excerpt) !== '') {
                                                    echo '<div class="skyrocket-event-excerpt" style="margin-top: 0.25em; font-size: 0.9em; opacity: 0.85;">' . esc_html($raw_excerpt) . '</div>';
                                                }
                                            }
                                            ?>
                                            </li>
                                        <?php endforeach; ?>
                                </ul>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

        <?php else: ?>
            <div class="skyrocket-calendar__nav">
                <a href="<?php echo esc_url($previous_url); ?>" aria-label="Previous month" class="xprevious-month"><?= $PREVIOUS_ARROW ?></a>
                <strong>
                    <?php echo esc_html($first->format('F Y')); ?>
                </strong>
                <a href="<?php echo esc_url($next_url); ?>" aria-label="Next month" class="xnext-month"><?= $NEXT_ARROW ?></a>
            </div>

            <table class="skyrocket-calendar__grid">
                <thead>
                    <tr>
                        <?php foreach (
                            [
                                'Mon',
                                'Tue',
                                'Wed',
                                'Thu',
                                'Fri',
                                'Sat',
                                'Sun'
                            ] as $weekday
                        ): ?>
                            <th scope="col">
                                <?php echo esc_html($weekday); ?>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>

                <tbody>
                    <?php
                    $dateNowString = date('Y-m-d');
                    $offset = (int) $first->format('N') - 1;
                    $number_of_days = (int) $last->format('j');
                    $cells = (int) ceil(
                        ($offset + $number_of_days) / 7
                    ) * 7;
                    ?>
                    <?php for ($cell = 0; $cell < $cells; $cell++): ?>
                        <?php
                        $day_number = $cell - $offset + 1;
                        $date_key = $first->format('Y-m-') . sprintf('%02d', $day_number);
                        if ($date_key == $dateNowString) {
                            $cell_class = "today";
                            $day_string = " (today)";
                        } else {
                            $cell_class = "";
                            $day_string = "";
                        }
                        ?>

                        <?php if ($cell % 7 === 0): ?>
                            <tr>
                            <?php endif; ?>

                            <td class="<?= $cell_class ?>">
                                <?php if (
                                    $day_number >= 1
                                    && $day_number <= $number_of_days
                                ): ?>

                                    <?php
                                    $cell_day_url = add_query_arg([
                                        'skyrocket_view' => 'day',
                                        'skyrocket_date' => $date_key,
                                    ], $base_url);
                                    ?>

                                    <span class="skyrocket-calendar__day">
                                        <a href="<?php echo esc_url($cell_day_url); ?>" style="text-decoration: none; color: inherit;">
                                            <?php echo esc_html($day_number); ?>
                                            <?= $day_string ?>
                                        </a>
                                    </span>

                                    <?php foreach (
                                        $days[$date_key] ?? [] as $item
                                    ): ?>
                                        <?php
                                        $time_label = !empty($item['all_day'])
                                            ? 'All day'
                                            : $item['start']->format('H:i') . ' - ' . $item['end']->format('H:i');
                                        $can_click = ($item['click_through'] ?? true) === true;
                                        ?>
                                        <?php $is_event_private = is_event_private($item['title']); ?>
                                        <?php if ($is_event_private) { ?>
                                            <span class="skyrocket-calendar__event">
                                                <small class="event-date">
                                                    <?php echo esc_html($time_label); ?>
                                                </small>

                                                <span class="private-event"><?php echo esc_html($item['title']); ?></span>
                                            </span>

                                        <?php } elseif ($can_click) { ?>
                                            <span class="skyrocket-calendar__event">
                                                <small class="event-date">
                                                    <?php echo esc_html($time_label); ?>
                                                </small>
                                                <a href="<?php echo esc_url($item['url']); ?>"
                                                    title="<?php echo esc_attr($item['title']); ?>">
                                                    <?php echo esc_html($item['title']); ?>
                                                </a>
                                            </span>
                                        <?php } else { ?>
                                            <span class="skyrocket-calendar__event">
                                                <small class="event-date">
                                                    <?php echo esc_html($time_label); ?>
                                                </small>
                                                <span><?php echo esc_html($item['title']); ?></span>
                                            </span>
                                        <?php } ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </td>

                            <?php if ($cell % 7 === 6): ?>
                            </tr>
                        <?php endif; ?>
                    <?php endfor; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <?php
    return (string) ob_get_clean();
}
add_shortcode(
    'pavilion_calendar',
    'skyrocket_events_calendar_shortcode'
);
add_shortcode(
    'skyrocket_calendar',
    'skyrocket_events_calendar_shortcode'
);