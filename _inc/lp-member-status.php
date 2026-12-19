<?php

/**
 * Membership status. Signers, highest priority first: Board Member, Contributing Member,
 * Active, Member. People who have not signed: Contributing Non-Signer if they have
 * donated, otherwise Non-Member (attending meetings does not change that).
 */
function lp_member_status($is_signer, $is_board_member, $is_contributor, $is_active)
{
    if (!$is_signer) return $is_contributor ? 'Contributing Non-Signer' : 'Non-Member';
    if ($is_board_member) return 'Board Member';
    if ($is_contributor) return 'Contributing Member';
    if ($is_active) return 'Active';
    return 'Member';
}

/**
 * Who attended a meeting in the 12 months before $date ('Y-m-d', itself excluded),
 * as an array with 'signer:ID' / 'person:ID' keys.
 */
function lp_active_attendees($date)
{
    global $wpdb;
    $attendance_table = $wpdb->prefix . 'lp_attendance';
    $since = (new DateTimeImmutable($date))->modify('-12 months')->format('Y-m-d');
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT DISTINCT att.signer_id, att.person_id
         FROM `$attendance_table` att
         JOIN `{$wpdb->posts}` post ON post.ID = att.event_id AND post.post_status IN ('publish', 'future')
         JOIN `{$wpdb->postmeta}` meta ON meta.post_id = post.ID AND meta.meta_key = '_EventStartDate'
         WHERE meta.meta_value >= %s AND meta.meta_value < %s",
        $since, $date
    ), ARRAY_A);
    $active = [];
    foreach ($rows ?: [] as $row) {
        $active[$row['signer_id'] ? 'signer:' . $row['signer_id'] : 'person:' . $row['person_id']] = true;
    }
    return $active;
}
