<?php

require_once('lp-tables-admin.php');
require_once('lp-member-status.php');

function lp_query_signers($limit = null, $offset = 0, $apply_filters = true, $count_only = false, $order_by = 'ID', $include_campaign_status = false)
{
    global $wpdb;

    $filters = ['CampaignStatus' => 'campaign.status', 'Campaign' => 'campaign.name', 'Reviewed' => 'signer.status', 'Email Status' => 'signer.email_status', 'Share Public' => 'signer.share_granted', 'Helper' => 'signer.is_helper', 'Supporter' => 'signer.is_supporter', 'Age' => 'signer.age', 'Collected By' => 'signer_proxy.name', 'Entered By' => 'users.display_name'];

    $table_name = $wpdb->prefix . 'lp_signer';
    $campaign_table = $wpdb->prefix . 'lp_campaign';
    $address_table = $wpdb->prefix . 'lp_address';
    $proxy_table = $wpdb->prefix . 'lp_proxy_signature';
    $wp_user_table = $wpdb->prefix . 'users';
    $query = "SELECT ";

    if ($count_only) {
        $query .= "COUNT(*) 'Count' ";
    } else {
        $query .= "campaign.name 'Campaign', campaign.slug,
                     signer.id 'ID', signer.status 'Reviewed', signer.created 'Created', signer.name 'Name', '' AS 'Status', signer.age 'Age', signer.photo_file 'Photo', signer.title 'Title', signer.email 'Email', signer.email_status 'Email Status', signer.phone 'Phone', signer.comments 'Comments', signer.share_granted 'Share Public', signer.is_helper 'Helper', signer.is_supporter 'Supporter', signer.is_board_member 'Board Member', signer.is_contributor 'Contributing Member',
                     address.line_1 'Line 1', address.line_2 'Line 2', address.city 'City', address.state 'State', address.zip 'Zip', address.neighborhood 'Neighborhood',
                     signer_proxy.name 'Collected By', users.display_name 'Entered By' ";
        if ($include_campaign_status) {
            $query .= ", campaign.status 'CampaignStatus' ";
        }
    }
    $query .= "FROM `$table_name` signer
              JOIN `$campaign_table` campaign ON campaign.id = signer.campaign_id
              JOIN `$address_table` address ON address.id = signer.address_id
              LEFT JOIN `$proxy_table` `proxy` ON `proxy`.signer_id = signer.id AND `proxy`.campaign_id = campaign.id
              LEFT JOIN `$table_name` signer_proxy ON signer_proxy.id = `proxy`.collected_by
              LEFT JOIN `$wp_user_table` users ON users.id = `proxy`.wp_user_id";
    if ($apply_filters) {
        $where = build_where('signers', $filters, ['CampaignStatus' => 'Active']);
        $query .= " WHERE $where";
    }
    if ($order_by && !$count_only) {
        $query .= " ORDER BY " . $order_by;
    }
    if (!$count_only && $limit !== null) {
        $query .= " LIMIT $limit OFFSET $offset";
    }

    //echo "<pre>$query</pre>";
    if ($count_only) {
        return $wpdb->get_results($query);
    }
    $rows = $wpdb->get_results($query, ARRAY_A) ?: [];
    $active = lp_signers_active_now();
    foreach ($rows as &$row) {
        $row['Status'] = lp_member_status(true, $row['Board Member'], $row['Contributing Member'], isset($active['signer:' . $row['ID']]));
    }
    unset($row);
    return $rows;
}

/** Attendees active as of now, counting any meeting held today. */
function lp_signers_active_now()
{
    return lp_active_attendees((new DateTimeImmutable(wp_date('Y-m-d')))->modify('+1 day')->format('Y-m-d'));
}

function lp_review_signers()
{
    if (!is_user_logged_in()) {
        echo 'You need to sign in to access this page.';
        return;
    }

    if (!current_user_can('moderate_comments')) {
        echo 'You do not have access to this page.';
        return;
    }

    // The whole signer list is embedded as JSON; lp-review-signers.js does the
    // filtering, paging, column choice, search and email lists in the browser.
    global $wpdb;
    $campaign_table = $wpdb->prefix . 'lp_campaign';
    $city_specific = $wpdb->get_col("SELECT DISTINCT city_specific FROM `$campaign_table` WHERE status = 'Active' AND city_specific IS NOT NULL AND city_specific <> ''");
    $data = [
        'rows' => lp_query_signers(apply_filters: false, include_campaign_status: true),
        'page' => 'lp-review-signers',
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('lp_review_signers'),
        // Cities pre-checked in the Email dialog; empty means every city.
        'defaultCities' => array_map('strtoupper', $city_specific ?: []),
    ];
    wp_enqueue_script('lp_review_signers', plugins_url('js/lp-review-signers.js', dirname(__FILE__)), array('jscookie'), LOCAL_PETITION_VERSION, true);
    wp_add_inline_script('lp_review_signers', 'window.lpSigners = ' . wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP) . ';', 'before');
    ?>
    <style>
        #lp-signers-app .lp-filters td { padding: 0 8px 4px 0; vertical-align: bottom; }
        #lp-signers-app .lp-pager a, #lp-signers-app .lp-pager b { margin-right: 10px; }
        #lp-signers-app .lp-bottom-buttons { margin: 1em 0; }
        .lp-dialog { max-width: 42em; width: 90vw; border: 1px solid #c3c4c7; border-radius: 4px; box-shadow: 0 5px 20px rgba(0,0,0,.2); }
        .lp-dialog h2 { margin-top: 0; padding-right: 2em; }
        .lp-dialog-close { position: absolute; top: 8px; right: 12px; background: none; border: 0; padding: 0 4px; font-size: 26px; line-height: 1; color: #646970; cursor: pointer; }
        .lp-dialog-close:hover, .lp-dialog-close:focus { color: #1d2327; }
        /* Tall enough for a full autocomplete list; only the details area scrolls. */
        .lp-search-dialog { height: min(36em, 92vh); }
        .lp-search-dialog[open] { display: flex; flex-direction: column; overflow: hidden; }
        .lp-search-dialog .lp-combo { flex: none; }
        .lp-search-details { flex: 1; min-height: 0; overflow: auto; border-top: 1px solid #c3c4c7; padding-top: 8px; }
        .lp-search-footer { flex: none; border-top: 1px solid #c3c4c7; padding-top: 10px; margin-top: 8px; }
        .lp-search-footer[hidden] { display: none; }
        .lp-search-message { margin-left: 8px; }
        .lp-details input.regular-text { width: 20em; max-width: 100%; }
        .lp-columns-lists { display: flex; gap: 12px; align-items: center; }
        .lp-columns-lists select { width: 14em; height: 18em; }
        .lp-columns-lists .lp-columns-buttons { display: flex; flex-direction: column; gap: 8px; }
        .lp-combo { position: relative; width: 25em; max-width: 100%; margin: 0.5em 0 1em; }
        .lp-combo input { width: 100%; box-sizing: border-box; }
        .lp-combo.open input { border-bottom-left-radius: 0; border-bottom-right-radius: 0; }
        .lp-combo ul { display: none; position: absolute; z-index: 10; top: 100%; left: 0; right: 0; margin: -1px 0 0; padding: 0; list-style: none;
            background: #fff; border: 1px solid #8c8f94; border-top-color: #dcdcde; border-radius: 0 0 4px 4px; box-shadow: 0 3px 6px rgba(0,0,0,.12); }
        .lp-combo.open ul { display: block; }
        .lp-combo li { margin: 0; padding: 6px 10px; cursor: pointer; }
        .lp-combo li.active, .lp-combo li[role=option]:hover { background: #2271b1; color: #fff; }
        .lp-combo li.more { color: #646970; cursor: default; font-style: italic; }
        .lp-details th { text-align: left; padding: 4px 16px 4px 0; vertical-align: top; white-space: nowrap; }
        .lp-details td { padding: 4px 0; white-space: pre-wrap; }
        .lp-email-options fieldset { margin: 0 0 12px; border: 1px solid #c3c4c7; padding: 6px 12px; }
        .lp-email-options label { margin-right: 14px; }
        .lp-city-picker { position: relative; display: inline-block; }
        .lp-city-panel { display: none; position: absolute; z-index: 10; background: #fff; border: 1px solid #8c8f94; padding: 8px; max-height: 14em; overflow: auto; min-width: 14em; box-shadow: 0 3px 6px rgba(0,0,0,.12); }
        .lp-city-picker.open .lp-city-panel { display: block; }
        .lp-city-panel label { display: block; margin: 0 0 4px; }
        .lp-email-result { max-height: 22em; overflow: auto; margin-top: 12px; }
        .lp-email-result textarea { width: 100%; box-sizing: border-box; }
    </style>
    <div id="lp-signers-app"><noscript>JavaScript is required to review signers.</noscript></div>
    <?php
}

function lp_fetch_signers_json_handler() {
    if (!current_user_can('moderate_comments')) {
        wp_die('You do not have access to this download.', '', ['response' => 403]);
    }
    $result = lp_query_signers(apply_filters: false);
    $header_output = false;
    $out = fopen('php://output', 'w');
    foreach ($result as $values) {
        if (!$header_output) {
            fputcsv($out, array_keys($values));
            $header_output = true;
        }
        fputcsv($out, array_values($values));
    }
    fclose($out);
    wp_die();
}

function lp_update_signer_handler()
{
    global $wpdb;
    check_ajax_referer('lp_review_signers', 'nonce');
    if (!current_user_can('moderate_comments')) {
        wp_send_json_error('Not authorized', 403);
    }
    $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
    $field = function ($key) {
        return isset($_POST[$key]) ? trim(sanitize_text_field(wp_unslash($_POST[$key]))) : '';
    };
    $email = $field('email');
    $phone = $field('phone');
    $email_status = $field('email_status');
    $reviewed = $field('reviewed');
    $is_board_member = $field('board_member') === '1' ? 1 : 0;
    $is_contributor = $field('contributing_member') === '1' ? 1 : 0;
    if (!$id) {
        wp_send_json_error('Unknown signer', 400);
    }
    if (mb_strlen($email) > 50 || mb_strlen($phone) > 20) {
        wp_send_json_error('Email can be at most 50 characters and phone at most 20.', 400);
    }
    if ($email !== '' && !is_email($email)) {
        wp_send_json_error('Email address is not valid.', 400);
    }
    if (!in_array($email_status, ['Unknown', 'Valid', 'Full', 'Invalid', 'Unsubscribed'], true)) {
        wp_send_json_error('Unknown email status', 400);
    }
    if (!in_array($reviewed, ['Unreviewed', 'Approved', 'Quarantined', 'Duplicate'], true)) {
        wp_send_json_error('Unknown review status', 400);
    }
    $table = $wpdb->prefix . 'lp_signer';
    // Empty email/phone are stored as NULL. approved_id records who last changed the
    // review status, so it is assigned before status (MySQL assigns left to right).
    $result = $wpdb->query($wpdb->prepare(
        "UPDATE `$table` SET email = NULLIF(%s, ''), phone = NULLIF(%s, ''), email_status = %s,
             approved_id = IF(status = %s, approved_id, %d), status = %s,
             is_board_member = %d, is_contributor = %d
         WHERE id = %d",
        $email, $phone, $email_status, $reviewed, get_current_user_id(), $reviewed, $is_board_member, $is_contributor, $id
    ));
    if ($result === false) {
        wp_send_json_error('Database error', 500);
    }
    $active = lp_signers_active_now();
    // Keyed like the signer rows, so the page can merge these straight into one.
    wp_send_json_success([
        'Email' => $email === '' ? null : $email,
        'Phone' => $phone === '' ? null : $phone,
        'Email Status' => $email_status,
        'Reviewed' => $reviewed,
        'Board Member' => (string) $is_board_member,
        'Contributing Member' => (string) $is_contributor,
        'Status' => lp_member_status(true, $is_board_member, $is_contributor, isset($active['signer:' . $id])),
    ]);
}
add_action('wp_ajax_lp_update_signer', 'lp_update_signer_handler');
