<?php
if ( !defined( 'ABSPATH' ) ) {
    exit;
} // Exit if accessed directly
/**
 * Get all the records if we don't already have them.
 *
 * @param  $url             , the orginal url or the paging next
 * @param  $current_records , the records (messages) gotten with the initial api call
 *
 * @return array, all the records
 */
function dt_facebook_get_object_with_paging( $url, $current_records = [] ) {
    $response = wp_remote_get( $url );
    $more_records = json_decode( $response['body'], true );
//    if ( !isset( $more_records["data"] ) ){
//        //@todo return error
//    }
    $current_records = array_map( 'unserialize', array_unique( array_map( 'serialize', array_merge( $current_records, $more_records['data'] ) ) ) );

    if ( !isset( $more_records['paging'] ) || !isset( $more_records['paging']['next'] ) ) {
        return $current_records;
    } else {
        return dt_facebook_get_object_with_paging( $more_records['paging']['next'], $current_records );
    }
}

function dt_facebook_find_contacts_with_ids( array $page_scoped_ids, ?string $app_scoped_id = null, ?string $app_id = null ): array {
    if ( sizeof( $page_scoped_ids ) === 0 && ( empty( $app_scoped_id ) || empty( $app_id ) ) ){
        return [];
    }
    $meta_query = '';
    $ids = $page_scoped_ids;
    if ( !empty( $app_scoped_id ) ) {
        $ids = array_merge( $page_scoped_ids, [ $app_scoped_id ] );
    }

    global $wpdb;
    foreach ( $ids as $id ){
        if ( !is_scalar( $id ) || (string) $id === '' ){
            continue;
        }
        $meta_query .= empty( $meta_query ) ? '' : ' OR ';
        $meta_query .= "( meta_key = 'facebook_data' AND meta_value LIKE '%" . esc_sql( $wpdb->esc_like( (string) $id ) ) . "%' )";
    }
    if ( empty( $meta_query ) ){
        return [];
    }

    //phpcs:disable
    // WordPress.WP.PreparedSQL.NotPrepare
    $posts = $wpdb->get_results( "
        SELECT ID, post_title AS name, post_type
        FROM $wpdb->posts
        INNER JOIN $wpdb->postmeta pm ON ( pm.post_id = ID )
        WHERE post_type = 'contacts'
        AND ( $meta_query )
    ", OBJECT );
    //phpcs:enable
    return $posts;
}

/**
 * The facebook_data value as stored by the sync. Values read through get_post_meta or DT_Posts are
 * already unserialized, so anything that is not an array is not trusted and treated as empty.
 */
function dt_facebook_data( $value ): array {
    return is_array( $value ) ? $value : [];
}

/**
 * Whether the contact's stored page or app scoped ids exactly include $id.
 */
function dt_facebook_contact_has_id( int $post_id, string $id ): bool {
    $facebook_data = dt_facebook_data( get_post_meta( $post_id, 'facebook_data', true ) );
    $ids = array_merge(
        array_values( (array) ( $facebook_data['app_scoped_ids'] ?? [] ) ),
        (array) ( $facebook_data['page_scoped_ids'] ?? [] )
    );
    return in_array( $id, array_map( 'strval', $ids ), true );
}

function dt_facebook_delete_data( string $post_type, int $post_id, bool $check_permissions = true ): bool{
    if ( !isset( $post_type, $post_id ) ) {
        return false;
    }

    global $wpdb;

    $wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->postmeta WHERE post_id = %s AND meta_key = 'facebook_data'", $post_id ) );
    //delete comments with type facebook
    $wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->comments WHERE comment_post_ID = %s AND comment_type = 'facebook'", $post_id ) );
    //delete the Facebook profile links
    $wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->postmeta WHERE post_id = %d AND meta_key LIKE %s", $post_id, $wpdb->esc_like( 'contact_facebook' ) . '%' ) );

    //delete the profile picture copied from Facebook; pictures stored before facebook_profile_pic_key existed are known by facebook_profile_pic_checked
    $picture_key = get_post_meta( $post_id, 'record_picture', true );
    $facebook_picture_key = get_post_meta( $post_id, 'facebook_profile_pic_key', true );
    $is_facebook_picture = !empty( $facebook_picture_key ) ? $picture_key === $facebook_picture_key : !empty( get_post_meta( $post_id, 'facebook_profile_pic_checked', true ) );
    if ( !empty( $picture_key ) && $is_facebook_picture ) {
        if ( class_exists( 'DT_Storage_API' ) && DT_Storage_API::is_enabled() ) {
            DT_Storage_API::delete_file( $picture_key );
        }
        delete_post_meta( $post_id, 'record_picture' );
    }
    delete_post_meta( $post_id, 'facebook_profile_pic_key' );
    delete_post_meta( $post_id, 'facebook_profile_pic_checked' );

    //add comment that facebook data was deleted
    DT_Posts::add_post_comment( 'contacts', $post_id, 'Facebook data deleted by request.', 'comment', [], $check_permissions );

    return true;
}
