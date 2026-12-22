<?php
if ( !defined( 'ABSPATH' ) ) {
    exit;
} // Exit if accessed directly

/*
 * Hooks that are always available on any request.
 */

add_filter( 'dt_search_extra_post_meta_fields', 'dt_add_fields_in_dt_search' );
add_filter( 'dt_custom_fields_settings', 'dt_facebook_fields', 50, 2 );
add_filter( 'dt_post_create_fields', 'dt_facebook_strip_facebook_data', 10, 2 );
add_filter( 'dt_post_update_fields', 'dt_facebook_strip_facebook_data', 10, 2 );
add_action( 'dt_contact_merged', 'dt_facebook_copy_facebook_data_on_merge', 10, 2 );
if ( ! wp_next_scheduled( 'daily_facebook_cron' ) ) {
    wp_schedule_event( strtotime( 'today 1am' ), 'daily', 'daily_facebook_cron' );
}
add_action( 'daily_facebook_cron', 'dt_facebook_daily_cron' );
add_filter( 'cron_schedules', 'dt_facebook_cron_schedules' );

function dt_facebook_cron_schedules( $schedules ) {
    if ( !isset( $schedules['5min'] ) ) {
        $schedules['5min'] = array(
            'interval' => 5 * 60,
            'display'  => __( 'Once every 5 minutes' )
        );
    }
    return $schedules;
}

// Whether the Facebook sync is writing, the only writer allowed to set facebook_data
function dt_facebook_sync_writing( ?bool $writing = null ): bool {
    static $is_writing = false;
    if ( $writing !== null ) {
        $is_writing = $writing;
    }
    return $is_writing;
}

function dt_facebook_strip_facebook_data( $fields, $post_type = '' ) {
    if ( $post_type === 'contacts' && is_array( $fields ) && !dt_facebook_sync_writing() ) {
        unset( $fields['facebook_data'] );
    }
    return $fields;
}

// Adds the Facebook ids of the archived contact to the primary contact, so new messages go to the primary contact
function dt_facebook_copy_facebook_data_on_merge( $primary_post_id, $archived_post_id ) {
    $primary = get_post_meta( $primary_post_id, 'facebook_data', true );
    $archived = get_post_meta( $archived_post_id, 'facebook_data', true );
    if ( !is_array( $archived ) || empty( $archived ) ) {
        return;
    }
    if ( !is_array( $primary ) || empty( $primary ) ) {
        update_post_meta( $primary_post_id, 'facebook_data', wp_slash( $archived ) );
        return;
    }

    $merged = $primary + $archived;
    foreach ( [ 'page_scoped_ids', 'page_ids', 'names', 'links', 'message_ids' ] as $key ) {
        $merged[$key] = array_values( array_unique( array_merge( (array) ( $primary[$key] ?? [] ), (array) ( $archived[$key] ?? [] ) ) ) );
    }
    // There is one app scoped id per app. The one of the archived contact is kept with the page scoped ids.
    $primary_app_ids = (array) ( $primary['app_scoped_ids'] ?? [] );
    $archived_app_ids = (array) ( $archived['app_scoped_ids'] ?? [] );
    $merged['app_scoped_ids'] = $primary_app_ids + $archived_app_ids;
    $merged['page_scoped_ids'] = array_values( array_unique( array_merge( $merged['page_scoped_ids'], array_values( array_diff( $archived_app_ids, $merged['app_scoped_ids'] ) ) ) ) );

    if ( strtotime( $archived['last_message_at'] ?? '' ) > strtotime( $primary['last_message_at'] ?? '' ) ) {
        $merged['last_message_at'] = $archived['last_message_at'];
    }
    // The count is of one conversation. Without it, the next sync compares the message ids.
    unset( $merged['message_count'] );
    update_post_meta( $primary_post_id, 'facebook_data', wp_slash( $merged ) );
}

function dt_add_fields_in_dt_search( $fields ){
    $fields[] = 'facebook_data';
    return $fields;
}

function dt_facebook_fields( array $fields, string $post_type = '' ) {
    //check if we are dealing with a contact
    if ( $post_type === 'contacts' ) {
        //check if the language field is already set
        if ( !isset( $fields['facebook_data'] ) ) {
            //define the language field
            $fields['facebook_data'] = [
                'name'    => __( 'Facebook Ids', 'disciple-tools-facebook' ),
                'type'    => 'array',
                'default' => []
            ];
            $fields['last_message_received'] = [
                'name'    => __( 'Last Message', 'disciple-tools-facebook' ),
                'type'    => 'date',
                'default' => '',
                'hidden' => true
            ];
        }

        if ( isset( $fields['reason_closed'] ) && !isset( $fields['reason_closed']['default']['closed_from_facebook'] ) ) {
            $fields['reason_closed']['default']['closed_from_facebook'] = __( 'Closed from Facebook', 'disciple-tools-facebook' );
        }
        if ( isset( $fields['overall_status'] ) && !isset( $fields['overall_status']['default']['from_facebook'] ) ){
            $fields['overall_status']['default'] = array_merge(
                [
                    'from_facebook' => [
                        'label' => __( 'From Facebook', 'disciple-tools-facebook' )
                    ]
                ],
                $fields['overall_status']['default']
            );
        }
    }
    //don't forget to return the update fields array
    return $fields;
}

function dt_facebook_daily_cron(){
    global $wpdb;
    $months = get_option( 'dt_facebook_close_after_months', '3' );
    if ( $months === '0' ){
        return;
    }

    $facebook_to_close = $wpdb->get_results(  $wpdb->prepare( "
        SELECT pm.post_id FROM $wpdb->postmeta pm
        INNER JOIN $wpdb->postmeta pm1 ON ( pm.post_id = pm1.post_id AND pm1.meta_key = 'last_modified' )
        WHERE pm.meta_key = 'overall_status' AND pm.meta_value = 'from_facebook'
        AND pm1.meta_value < %d
        LIMIT 300
    ", time() - 24 * 3600 * ( 30 * (int) $months ) ), ARRAY_A );
    $my_id = get_current_user_id();
    wp_set_current_user( 0 );
    $current_user = wp_get_current_user();
    $current_user->display_name = 'Facebook Extension';
    foreach ( $facebook_to_close as $post ){
        DT_Posts::update_post( 'contacts', $post['post_id'], [
            'overall_status' => 'closed',
            'reason_closed' => 'no_longer_responding'
        ], true, false );
        DT_Posts::add_post_comment( 'contacts',
            $post['post_id'],
            'This contact was automatically closed due to inactivity.',
            'comment',
            [
                'user_id' => 0,
                'comment_author' => __( 'Facebook Extension', 'disciple_tools' )
            ],
            false,
            true
        );
    }
    wp_set_current_user( $my_id );
}
