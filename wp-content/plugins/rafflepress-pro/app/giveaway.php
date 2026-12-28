<?php
// Prevent direct file access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Get Giveaway Lists
 */
function rafflepress_pro_get_giveaway_list() {
	if ( check_ajax_referer( 'rafflepress_pro_get_giveaway_list' ) ) {
		global $wpdb;

		$tablename = $wpdb->prefix . 'rafflepress_giveaways';

		$sql = "SELECT id,name FROM $tablename";

		$sql .= ' WHERE deleted_at is null ORDER BY name asc ';

		$response = $wpdb->get_results( $sql );

		wp_send_json( $response );
	}
}



/*
 * Secure Giveaway Creation Handler (AJAX/POST-based)
 */
function rafflepress_pro_create_giveaway_handler() {
	// Handle both AJAX and regular POST requests
	$is_ajax = defined( 'DOING_AJAX' ) && DOING_AJAX;
	
	// Verify nonce with action-specific context
	$nonce_valid = false;
	if ( isset( $_POST['_rafflepress_nonce'] ) ) {
		$nonce_valid = wp_verify_nonce( $_POST['_rafflepress_nonce'], 'rafflepress_create_giveaway' );
	}
	
	if ( ! $nonce_valid ) {
		if ( $is_ajax ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please try again.', 'rafflepress-pro' ) ) );
		} else {
			wp_die(
				esc_html__( 'Security check failed. Please try again.', 'rafflepress-pro' ),
				esc_html__( 'Security Error', 'rafflepress-pro' ),
				array( 'response' => 403 )
			);
		}
	}

	// Check user capabilities
	if ( ! current_user_can( apply_filters( 'rafflepress_create_giveaway_capability', 'edit_others_posts' ) ) ) {
		$error_message = __( 'You do not have sufficient permissions to create giveaways.', 'rafflepress-pro' );
		if ( $is_ajax ) {
			wp_send_json_error( array( 'message' => $error_message ) );
		} else {
			wp_die( esc_html( $error_message ), esc_html__( 'Insufficient Permissions', 'rafflepress-pro' ), array( 'response' => 403 ) );
		}
	}

	// Duplicate prevention mechanism
	$user_id = get_current_user_id();
	$recent_creation = get_user_meta( $user_id, '_rafflepress_creating_giveaway', true );
	
	if ( $recent_creation && ( time() - $recent_creation < 10 ) ) {
		$error_message = __( 'Please wait before creating another giveaway.', 'rafflepress-pro' );
		if ( $is_ajax ) {
			wp_send_json_error( array( 'message' => $error_message ) );
		} else {
			wp_die( esc_html( $error_message ) );
		}
	}
	
	// Set creation timestamp
	update_user_meta( $user_id, '_rafflepress_creating_giveaway', time() );

	global $wpdb;
	$tablename = $wpdb->prefix . 'rafflepress_giveaways';

	// Get app settings
	$timezone = 'UTC';
	
	$rafflepress_settings = get_option( 'rafflepress_settings' );
	if ( ! empty( $rafflepress_settings ) ) {
		$rafflepress_settings = json_decode( $rafflepress_settings );
		if ( ! empty( $rafflepress_settings->default_timezone ) ) {
			$timezone = sanitize_text_field( $rafflepress_settings->default_timezone );
		}
	}
	

	// Create giveaway data
	$starts = gmdate( 'c', strtotime( ' + 2 days' ) );
	$ends   = gmdate( 'c', strtotime( ' + 16 days' ) );

	require_once RAFFLEPRESS_PRO_PLUGIN_PATH . 'resources/giveaway-templates/basic-giveaway.php';
	$settings           = json_decode( $rafflepress_basic_giveaway );
	$settings->starts   = $starts;
	$settings->ends     = $ends;
	$settings->timezone = $timezone;
	// Note: Don't store is_new in database - it's a runtime property
	$settings           = wp_json_encode( $settings );

	// Database insert with error handling
	$result = $wpdb->insert(
		$tablename,
		array(
			'name'                => '',
			'giveawaytemplate_id' => 'basic-giveaway',
			'starts'              => null,
			'ends'                => null,
			'settings'            => $settings,
			'uuid'                => wp_generate_uuid4(),
		),
		array( '%s', '%s', '%s', '%s', '%s', '%s' )
	);

	if ( $result === false ) {
		delete_user_meta( $user_id, '_rafflepress_creating_giveaway' );
		$error_message = __( 'Failed to create giveaway. Please try again.', 'rafflepress-pro' );
		if ( $is_ajax ) {
			wp_send_json_error( array( 'message' => $error_message ) );
		} else {
			wp_die( esc_html( $error_message ) );
		}
	}

	$id = $wpdb->insert_id;
	$giveaway_name = esc_html__( 'New Giveaway', 'rafflepress-pro' ) . " (ID #$id)";

	// Update name
	$wpdb->update(
		$tablename,
		array( 'name' => $giveaway_name ),
		array( 'id' => $id ),
		array( '%s' ),
		array( '%d' )
	);

	// Clear creation timestamp
	delete_user_meta( $user_id, '_rafflepress_creating_giveaway' );

	if ( $is_ajax ) {
		// Get the complete settings for AJAX response
		$settings_object = json_decode( $settings, true );
		
		// Return complete giveaway data for AJAX requests
		wp_send_json_success( array(
			'id' => $id,
			'name' => $giveaway_name,
			'giveawaytemplate_id' => 'basic-giveaway',
			'settings' => $settings_object,
			'redirect_url' => add_query_arg( 
				array(
					'page' => 'rafflepress_pro_builder',
					'_wpnonce' => wp_create_nonce( 'rafflepress_builder_' . $id ),
					'id' => $id
				),
				admin_url( 'admin.php' )
			) . '#/template/' . $id
		) );
	} else {
		// Secure redirect for regular POST requests
		$redirect_url = add_query_arg( 
			array(
				'page' => 'rafflepress_pro_builder',
				'_wpnonce' => wp_create_nonce( 'rafflepress_builder_' . $id ),
				'id' => $id
			),
			admin_url( 'admin.php' )
		) . '#/template/' . $id;
		
		wp_safe_redirect( $redirect_url );
		exit();
	}
}

/*
 * Giveaway Datatable
 */
function rafflepress_pro_giveaway_datatable() {
	if ( check_ajax_referer( 'rafflepress_pro_giveaway_datatable' ) ) {
		$data         = array( '' );
		$current_page = 1;
		if ( ! empty( absint( $_GET['current_page'] ) ) ) {
			$current_page = absint( $_GET['current_page'] );
		}
		$per_page = 10;

		$filter = null;
		if ( ! empty( $_GET['filter'] ) ) {
			$filter = sanitize_text_field( $_GET['filter'] );
			if ( $filter == 'all' ) {
				$filter = null;
			}
		}

		if ( ! empty( $_GET['s'] ) ) {
			$filter = null;
		}

		// Get records
		global $wpdb;
		$tablename              = $wpdb->prefix . 'rafflepress_giveaways';
		$entries_tablename      = $wpdb->prefix . 'rafflepress_entries';
		$constestants_tablename = $wpdb->prefix . 'rafflepress_contestants';

		$sql = "SELECT *,
        (select count(*) from $entries_tablename where
        $tablename.`id` = $entries_tablename.`giveaway_id` and deleted_at IS NULL) as `entries_count`,
        (select count(*) from $constestants_tablename where
        $tablename.`id` = $constestants_tablename.`giveaway_id`) as `contestants_count` 
        FROM $tablename";

		$sql .= ' WHERE 1 = 1  ';

		if ( ! empty( $filter ) ) {
			if ( esc_sql( $filter ) == 'running' ) {
				$sql .= ' AND  UTC_TIMESTAMP() > starts AND deleted_at is null';
				$sql .= ' AND  UTC_TIMESTAMP() < ends ';
				$sql .= ' AND  active = 1 ';
			}
			if ( esc_sql( $filter ) == 'upcoming' ) {
				$sql .= ' AND  UTC_TIMESTAMP() < starts AND deleted_at is null';
				$sql .= ' AND  active = 1 ';
			}
			if ( esc_sql( $filter ) == 'ended' ) {
				$sql .= ' AND deleted_at is null ';
				$sql .= ' AND  UTC_TIMESTAMP() > ends ';
				$sql .= ' AND  active = 1 ';
			}
			if ( esc_sql( $filter ) == 'needs_winners' ) {
				$tablename2 = $wpdb->prefix . 'rafflepress_contestants';
				$sql       .= ' AND deleted_at is null ';
				$sql       .= ' AND  UTC_TIMESTAMP() > ends ';
				$sql       .= ' AND  active = 1 ';
				$sql       .= " AND  giveawaytemplate_id = 'basic_giveaway'";
				$sql       .= " AND  NOT EXISTS (SELECT 1 FROM $tablename2 WHERE giveaway_id = $tablename.id AND winner = 1)";
			}
			if ( esc_sql( $filter ) == 'archived' ) {
				$sql .= ' AND deleted_at is not null';
			}
		} else {
			$sql .= ' AND deleted_at is null';
		}

		if ( ! empty( $_GET['s'] ) ) {
			$sql .= " AND id LIKE '%" . esc_sql( trim( sanitize_text_field( $_GET['s'] ) ) ) . "%' OR name LIKE '%" . esc_sql( trim( sanitize_text_field( $_GET['s'] ) ) ) . "%'";
		}

		if ( ! empty( $_GET['orderby'] ) ) {
			$orderby = esc_sql(sanitize_text_field($_GET['orderby']));
			if ( $orderby == 'status' ) {
				$sql .= ' ORDER BY starts';
			}
			if ( $orderby == 'entries' ) {
				$sql .= ' ORDER BY entries_count';
			}
			if ( $orderby == 'contestants' ) {
				$sql .= ' ORDER BY contestants_count';
			}

			if ( esc_sql(sanitize_text_field( $_GET['order'] )) === 'desc' ) {
				$order = 'DESC';
			} else {
				$order = 'ASC';
			}
			$sql .= ' ' . $order;
		} else {
			$sql .= ' ORDER BY created_at DESC';
		}

		$sql .= " LIMIT $per_page";
		if ( empty( $_POST['s'] ) ) {
			$sql .= ' OFFSET ' . ( $current_page - 1 ) * $per_page;
		}

		$results = $wpdb->get_results( $sql );

		$data = array();
		foreach ( $results as $v ) {

			// Format Date
			$created_at = gmdate( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $v->created_at ) );

			$status = __( 'Draft - ', 'rafflepress-pro' ) . '|needs_setup';
			if ( $v->starts != '0000-00-00 00:00:00' && $v->ends != '0000-00-00 00:00:00' ) {
				if ( ! empty( $v->starts ) && ! empty( $v->ends ) ) {
					if ( time() < strtotime( $v->starts . ' UTC' ) ) {
						$status = __( 'Scheduled - Starts in', 'rafflepress-pro' ) . ' ' . human_time_diff( time(), strtotime( $v->starts . ' UTC' ) ) . '|start_now';
					} elseif ( time() > strtotime( $v->starts . ' UTC' ) && time() < strtotime( $v->ends . ' UTC' ) ) {
						$status = __( 'Running - Ends in', 'rafflepress-pro' ) . ' ' . human_time_diff( time(), strtotime( $v->ends . ' UTC' ) ) . '|end_now';
					} elseif ( time() > strtotime( $v->ends . ' UTC' ) ) {
						//$status = __('Ended', 'rafflepress').' '.human_time_diff(time(), strtotime($v->ends." UTC")).' ago';
						$status = __( 'Ended', 'rafflepress-pro' ) . ' - ';
						if ( strpos( $v->giveawaytemplate_id, 'giveaway' ) !== false ) {
							$tablename = $wpdb->prefix . 'rafflepress_contestants';
							$sql       = "SELECT count(id) FROM $tablename WHERE giveaway_id = %d AND winner = 1";
							$safe_sql  = $wpdb->prepare( $sql, absint( $v->id ) );
							$winners   = $wpdb->get_var( $safe_sql );
							if ( empty( $winners ) ) {
								$needs_winners = '|needs_winners';
								$status        = $status . $needs_winners;
							} else {
								$see_winners = '|see_winners';
								$status      = $status . $see_winners;
							}
						}
					}
				}
			}

			if ( empty( $v->active ) ) {
				$status = __( 'Disabled', 'rafflepress-pro' );
			}

			$contestants = $v->contestants_count;
			$entries     = $v->entries_count;

			$active = $v->active;
			if ( $active == 1 ) {
				$active = true;
			} else {
				$active = false;
			}

			$type = '';
			if ( $v->giveawaytemplate_id == 'basic_giveaway' ) {
				$type = __( 'Classic Giveaway', 'rafflepress-pro' );
			} elseif ( $v->giveawaytemplate_id == 'leaderboard_giveaway' ) {
				$type = __( 'Leaderboard Giveaway', 'rafflepress-pro' );
			} elseif ( $v->giveawaytemplate_id == 'reward_giveaway' ) {
				$type = __( 'Rewards Giveaway', 'rafflepress-pro' );
			} elseif ( $v->giveawaytemplate_id == 'milestone_rewards_giveaway' ) {
				$type = __( 'Milestone Rewards Giveaway', 'rafflepress-pro' );
			} elseif ( $v->giveawaytemplate_id == 'pre_launch_giveaway' ) {
				$type = __( 'Pre Launch Giveaway', 'rafflepress-pro' );
			}

			$settings = json_decode( $v->settings );

			if ( empty( $v->starts ) || $v->starts == '0000-00-00 00:00:00' ) {
				$starts = __( 'N/A', 'rafflepress-pro' );
			} else {
				$starts = $date = gmdate( get_option( 'date_format' ), strtotime( $settings->starts ) );
			}

			if ( empty( $v->ends ) || $v->ends == '0000-00-00 00:00:00' ) {
				$ends = __( 'N/A', 'rafflepress-pro' );
			} else {
				$ends = $date = gmdate( get_option( 'date_format' ), strtotime( $settings->ends ) );
			}

			// Check if it has Image Submissions or Polls
			$has_images = false;
			$has_polls  = false;
			if ( ! empty( $v->settings ) ) {
				$settings = json_decode( $v->settings );
				if ( ! empty( $settings->entry_options ) ) {
					$entry_options = $settings->entry_options;
					foreach ( $entry_options as $v2 ) {
						if ( $v2->type == 'submit-image' ) {
							$has_images = true;
						}
						if ( $v2->type == 'polls-surveys' ) {
							$has_polls = true;
						}
					}
				}
			}

			// Load Data

			$data[] = array(
				'id'          => $v->id,
				'name'        => $v->name,
				'type'        => $type,
				'status'      => $status,
				'starts'      => $starts,
				'ends'        => $ends,
				'contestants' => $contestants,
				'entries'     => $entries,
				'active'      => $active,
				'created_at'  => $created_at,
				'has_images'  => $has_images,
				'has_polls'   => $has_polls,
			);
		}

		$totalitems = rafflepress_pro_giveaway_get_data_total( $filter );
		$views      = rafflepress_pro_giveaway_get_views( $filter );

		$response = array(
			'rows'        => $data,
			'totalitems'  => $totalitems,
			'totalpages'  => ceil( $totalitems / 10 ),
			'currentpage' => $current_page,
			'views'       => $views,
		);

		wp_send_json( $response );
	}
}


function rafflepress_pro_giveaway_get_data_total( $filter = null ) {
	global $wpdb;

	$tablename = $wpdb->prefix . 'rafflepress_giveaways';

	$sql = "SELECT count(id) FROM $tablename";

	$sql .= ' WHERE 1 = 1 ';

	if ( ! empty( $filter ) ) {
		if ( esc_sql( $filter ) == 'running' ) {
			$sql .= ' AND  UTC_TIMESTAMP() > starts ';
			$sql .= ' AND  UTC_TIMESTAMP() < ends ';
			$sql .= ' AND  active = 1 ';
			$sql .= ' AND deleted_at is null';
		}
		if ( esc_sql( $filter ) == 'upcoming' ) {
			$sql .= ' AND  UTC_TIMESTAMP() < starts ';
			$sql .= ' AND  active = 1 ';
			$sql .= ' AND deleted_at is null';
		}
		if ( esc_sql( $filter ) == 'ended' ) {
			$sql .= ' AND  UTC_TIMESTAMP() > ends ';
			$sql .= ' AND  active = 1 ';
			$sql .= ' AND deleted_at is null';
		}
		if ( esc_sql( $filter ) == 'needs_winners' ) {
			$tablename2 = $wpdb->prefix . 'rafflepress_contestants';
			$sql       .= ' AND  UTC_TIMESTAMP() > ends ';
			$sql       .= ' AND  active = 1 ';
			$sql       .= " AND  giveawaytemplate_id = 'basic_giveaway'";
			$sql       .= " AND  NOT EXISTS (SELECT 1 FROM $tablename2 WHERE giveaway_id = $tablename.id AND winner = 1)";
			$sql       .= ' AND deleted_at is null';
		}
		if ( esc_sql( $filter ) == 'archived' ) {
			$sql .= ' AND deleted_at is not null';
		}
	} else {
		$sql .= ' AND deleted_at is null';
	}

	if ( ! empty( $_GET['s'] ) ) {
		$sql .= " AND name LIKE '%" . esc_sql( sanitize_text_field( $_GET['s'] ) ) . "%'";
	}

	$results = $wpdb->get_var( $sql );
	return $results;
}



function rafflepress_pro_giveaway_get_views( $filter = null ) {
	$views   = array();
	$current = ( ! empty( $filter ) ? $filter : 'all' );
	$current = sanitize_text_field( $current );

	global $wpdb;
	$tablename = $wpdb->prefix . 'rafflepress_giveaways';

	//All link
	$sql = "SELECT count(id) FROM $tablename";

	$sql .= ' WHERE 1 = 1 AND deleted_at is null ';

	$results      = $wpdb->get_var( $sql );
	$class        = ( $current == 'all' ? ' class="current"' : '' );
	$all_url      = remove_query_arg( 'filter' );
	$views['all'] = $results;

	//Running link
	$sql  = "SELECT count(id) FROM $tablename";
	$sql .= ' WHERE 1 = 1 AND deleted_at is null ';
	$sql .= ' AND  UTC_TIMESTAMP() > starts ';
	$sql .= ' AND  UTC_TIMESTAMP() < ends ';
	$sql .= ' AND  active = 1 ';

	$results          = $wpdb->get_var( $sql );
	$running_url      = add_query_arg( 'filter', 'running' );
	$class            = ( $current == 'running' ? ' class="current"' : '' );
	$views['running'] = $results;

	//Upcoming link
	$sql  = "SELECT count(id) FROM $tablename";
	$sql .= ' WHERE 1 = 1 AND deleted_at is null ';
	$sql .= ' AND  UTC_TIMESTAMP() < starts ';
	$sql .= ' AND  active = 1 ';

	$results           = $wpdb->get_var( $sql );
	$upcoming_url      = add_query_arg( 'filter', 'upcoming' );
	$class             = ( $current == 'upcoming' ? ' class="current"' : '' );
	$views['upcoming'] = $results;

	//Ended link
	$sql  = "SELECT count(id) FROM $tablename";
	$sql .= ' WHERE 1 = 1 AND deleted_at is null ';
	$sql .= ' AND  UTC_TIMESTAMP() > ends ';
	$sql .= ' AND  active = 1 ';

	$results        = $wpdb->get_var( $sql );
	$ended_url      = add_query_arg( 'filter', 'ended' );
	$class          = ( $current == 'ended' ? ' class="current"' : '' );
	$views['ended'] = $results;

	//Needs Winners link
	$tablename2 = $wpdb->prefix . 'rafflepress_contestants';
	$sql        = "SELECT count(id) FROM $tablename ";
	$sql       .= ' WHERE 1 = 1 ';
	$sql       .= ' AND deleted_at is null ';
	$sql       .= ' AND  UTC_TIMESTAMP() > ends ';
	$sql       .= ' AND  active = 1 ';
	$sql       .= " AND  giveawaytemplate_id = 'basic_giveaway'";
	$sql       .= " AND  NOT EXISTS (SELECT 1 FROM $tablename2 WHERE giveaway_id = $tablename.id AND winner = 1)";

	$results                = $wpdb->get_var( $sql );
	$needs_winners_url      = add_query_arg( 'filter', 'needs_winners' );
	$class                  = ( $current == 'needs_winners' ? ' class="current"' : '' );
	$views['needs_winners'] = $results;

	//Archived link
	$sql  = "SELECT count(id) FROM $tablename";
	$sql .= ' WHERE 1 = 1 AND deleted_at is not null ';

	$results           = $wpdb->get_var( $sql );
	$archived_url      = add_query_arg( 'filter', 'archived' );
	$class             = ( $current == 'archived' ? ' class="current"' : '' );
	$views['archived'] = $results;

	return $views;
}

/*
 * Duplicate Giveaway
 */

function rafflepress_pro_duplicate_giveaway() {
	if ( check_ajax_referer( 'rafflepress_pro_duplicate_giveaway' ) ) {
		$id = '';
		if ( ! empty( $_GET['id'] ) ) {
			$id = absint( $_GET['id'] );
		}

		// Get the giveaway of the id passed in.
		global $wpdb;
		$tablename = $wpdb->prefix . 'rafflepress_giveaways';
		$sql       = "SELECT * FROM $tablename";
		$sql      .= ' WHERE id = %d';
		$safe_sql  = $wpdb->prepare( $sql, $id );
		$result    = $wpdb->get_row( $safe_sql );

		if ( ! empty( $result ) ) {
			$r = $wpdb->insert(
				$tablename,
				array(
					'name'                => $result->name . ' ' . __( 'Copy', 'rafflepress-pro' ),
					'settings'            => $result->settings,
					'starts'              => $result->starts,
					'ends'                => $result->ends,
					'active'              => $result->active,
					'giveawaytemplate_id' => $result->giveawaytemplate_id,
					'uuid'                => wp_generate_uuid4(),
				),
				array(
					'%s',
					'%s',
					'%s',
					'%s',
					'%d',
					'%s',
					'%s',
				)
			);
		}

		wp_send_json( array( 'status' => true ) );
	}
}


/*
* Archive Selected Giveaway
*/
function rafflepress_pro_archive_selected_giveaways() {
	if ( check_ajax_referer( 'rafflepress_pro_archive_selected_giveaways' ) ) {
		if ( current_user_can( apply_filters( 'rafflepress_list_users_capability', 'list_users' ) ) ) {
			if ( ! empty( $_GET['ids'] ) ) {
				$ids          = array_map( 'intval', explode( ',', $_GET['ids'] ) );
				$how_many     = count( $ids );
				$placeholders = array_fill( 0, $how_many, '%d' );
				$format       = implode( ', ', $placeholders );

				global $wpdb;
				$tablename = $wpdb->prefix . 'rafflepress_giveaways';
				$sql       = 'UPDATE ' . $tablename . " SET deleted_at = CURRENT_TIMESTAMP() WHERE id IN ( $format )";
				$safe_sql  = $wpdb->prepare( $sql, $ids );
				$result    = $wpdb->query( $safe_sql );
				if ( $result ) {
					wp_send_json( array( 'status' => true ) );
				}
			}
		}
	}
}

/*
* Unarchive Selected Giveaway
*/
function rafflepress_pro_unarchive_selected_giveaways( $ids ) {
	if ( check_ajax_referer( 'rafflepress_pro_unarchive_selected_giveaways' ) ) {
		if ( current_user_can( apply_filters( 'rafflepress_list_users_capability', 'list_users' ) ) ) {
			if ( ! empty( $_GET['ids'] ) ) {
				$ids          = array_map( 'intval', explode( ',', $_GET['ids'] ) );
				$how_many     = count( $ids );
				$placeholders = array_fill( 0, $how_many, '%d' );
				$format       = implode( ', ', $placeholders );

				global $wpdb;
				$tablename = $wpdb->prefix . 'rafflepress_giveaways';
				$sql       = 'UPDATE ' . $tablename . " SET deleted_at = NULL WHERE id IN ( $format )";
				$safe_sql  = $wpdb->prepare( $sql, $ids );
				$result    = $wpdb->query( $safe_sql );
				if ( $result ) {
					wp_send_json( array( 'status' => true ) );
				}
			}
		}
	}
}

/*
* Delete Archived Giveaway
*/
function rafflepress_pro_delete_archived_giveaways() {
	if ( check_ajax_referer( 'rafflepress_pro_delete_archived_giveaways' ) ) {
		if ( current_user_can( apply_filters( 'rafflepress_list_users_capability', 'list_users' ) ) ) {
			global $wpdb;
			$tablename = $wpdb->prefix . 'rafflepress_giveaways';

			$sql  = "SELECT id FROM $tablename";
			$sql .= ' WHERE deleted_at is not null';
			$ids  = $wpdb->get_col( $sql );

			$how_many     = count( $ids );
			$placeholders = array_fill( 0, $how_many, '%d' );
			$format       = implode( ', ', $placeholders );

			// Delete giveaways
			$sql      = 'DELETE FROM ' . $tablename . " WHERE id IN ($format )";
			$safe_sql = $wpdb->prepare( $sql, $ids );
			$result   = $wpdb->query( $safe_sql );

			// Deleted contestants
			$tablename = $wpdb->prefix . 'rafflepress_contestants';
			$sql       = 'DELETE FROM ' . $tablename . " WHERE giveaway_id IN ($format )";
			$safe_sql  = $wpdb->prepare( $sql, $ids );
			$result    = $wpdb->query( $safe_sql );

			// Delete entries
			$tablename = $wpdb->prefix . 'rafflepress_entries';
			$sql       = 'DELETE FROM ' . $tablename . " WHERE giveaway_id IN ($format )";
			$safe_sql  = $wpdb->prepare( $sql, $ids );
			$result    = $wpdb->query( $safe_sql );

			wp_send_json( array( 'status' => true ) );
		}
	}
}

/*
 * Start Giveaway Now
 */

function rafflepress_pro_start_giveaway() {
	if ( check_ajax_referer( 'rafflepress_pro_start_giveaway' ) ) {
		$id = '';
		if ( ! empty( $_GET['id'] ) ) {
			$id = absint( $_GET['id'] );
		}

		global $wpdb;
		$tablename = $wpdb->prefix . 'rafflepress_giveaways';
		$sql       = "SELECT * FROM $tablename";
		$sql      .= ' WHERE id = %d';
		$safe_sql  = $wpdb->prepare( $sql, $id );
		$result    = $wpdb->get_row( $safe_sql );

		$starts = gmdate( 'Y-m-d H:i:s', time() - 60 );

		$settings         = json_decode( $result->settings );
		$settings->starts = $starts;
		$settings         = wp_json_encode( $settings );

		$r = $wpdb->update(
			$tablename,
			array(
				'starts'   => $starts,
				'settings' => $settings,
			),
			array( 'id' => $id ),
			array(
				'%s',
				'%s',
			),
			array( '%d' )
		);

		wp_send_json( array( 'status' => true ) );
	}
}


/*
 * End Giveaway Now
 */

function rafflepress_pro_end_giveaway() {
	if ( check_ajax_referer( 'rafflepress_pro_end_giveaway' ) ) {
		$id = '';
		if ( ! empty( $_GET['id'] ) ) {
			$id = absint( $_GET['id'] );
		}

		global $wpdb;
		$tablename = $wpdb->prefix . 'rafflepress_giveaways';
		$sql       = "SELECT * FROM $tablename";
		$sql      .= ' WHERE id = %d';
		$safe_sql  = $wpdb->prepare( $sql, $id );
		$result    = $wpdb->get_row( $safe_sql );

		$ends = gmdate( 'Y-m-d H:i:s', time() - 60 );

		$settings       = json_decode( $result->settings );
		$settings->ends = $ends;
		$settings       = wp_json_encode( $settings );

		$r = $wpdb->update(
			$tablename,
			array(
				'ends'     => $ends,
				'settings' => $settings,
			),
			array( 'id' => $id ),
			array(
				'%s',
				'%s',
			),
			array( '%d' )
		);
		 wp_send_json( array( 'status' => true ) );
	}
}


/*
 * enable Disable Giveaway
 */

function rafflepress_pro_enable_disable_giveaway() {
	if ( check_ajax_referer( 'rafflepress_pro_enable_disable_giveaway' ) ) {
		$id = '';
		if ( ! empty( $_GET['id'] ) ) {
			$id = absint( $_GET['id'] );
		}

		$active = true;
		if ( ! empty( $_GET['current_state'] ) && $_GET['current_state'] != 'true' ) {
			$active = false;
		}

		// Get the giveaway of the id passed in.
		global $wpdb;
		$tablename = $wpdb->prefix . 'rafflepress_giveaways';
		$r         = $wpdb->update(
			$tablename,
			array(
				'active' => $active,
			),
			array( 'id' => $id ),
			array(
				'%d',

			),
			array( '%d' )
		);
		if ( $active ) {
			wp_send_json( array( 'status' => 'enabled' ) );
		} else {
			wp_send_json( array( 'status' => 'disabled' ) );
		}
	}
}


/*
 * Save Slug
 **/

function rafflepress_pro_save_slug() {
	if ( check_ajax_referer( 'rafflepress_pro_save_slug' ) ) {

		// Validate
		$errors = array();
		// if(!is_email($_POST['product']['email'])){
		//     $errors['email'] = 'Please enter a valid email.';
		// }

		if ( ! empty( $errors ) ) {
			header( 'Content-Type: application/json' );
			header( 'Status: 400 Bad Request' );
			echo json_encode( $errors );
			exit();
		}

		$_POST = stripslashes_deep( $_POST );

		global $wpdb;
		$tablename = $wpdb->prefix . 'rafflepress_giveaways';

		$giveaway_slug = sanitize_title( $_POST['giveaway_slug'] );

		// see if a slug exists for this giveaway
		$sql             = "SELECT slug FROM $tablename WHERE id = %d";
		$safe_sql        = $wpdb->prepare( $sql, absint( $_POST['giveaway_id'] ) );
		$this_slug_exist = $wpdb->get_var( $safe_sql );
		if ( ! empty( $giveaway_slug ) ) {
			if ( empty( $this_slug_exist ) || $this_slug_exist != $giveaway_slug ) {

				// check if slug exists first
				$sql        = "SELECT * FROM $tablename WHERE slug = %s";
				$safe_sql   = $wpdb->prepare( $sql, $giveaway_slug );
				$slug_exist = $wpdb->get_row( $safe_sql );

				if ( ! empty( $slug_exist ) ) {
					$response = array(
						'status' => 'error',
						'msg'    => __( 'Sorry this url already exists. Please choose a new one.', 'rafflepress-pro' ),
					);
					wp_send_json( $response );
				}

				// check wp posts table
				if ( ! empty( $giveaway_slug ) ) {
					$tableposts      = $wpdb->prefix . 'posts';
					$sql             = "SELECT * FROM $tableposts WHERE post_name = %s";
					$safe_sql        = $wpdb->prepare( $sql, $giveaway_slug );
					$post_slug_exist = $wpdb->get_row( $safe_sql );

					if ( ! empty( $post_slug_exist ) ) {
						$response = array(
							'status' => 'error',
							'msg'    => __( 'Sorry this url already exists. Please choose a new one.', 'rafflepress-pro' ),
						);
						wp_send_json( $response );
					}
				}
			}
		}

		$status = '';
		if ( ! empty( $_POST['giveaway_id'] ) ) {
			$giveaway_id = absint( $_POST['giveaway_id'] );
			// Update
			$r      = $wpdb->update(
				$tablename,
				array(
					'slug' => $giveaway_slug,
				),
				array( 'id' => $giveaway_id ),
				array(
					'%s',
				),
				array( '%d' )
			);
			$status = 'updated';
		}

		$response = array(
			'status' => $status,
			'id'     => $giveaway_id,
		);

		wp_send_json( $response );
	}
}

/*
 * Validate Hex Color
 */
function rafflepress_pro_is_valid_hex_color($color) {
	return preg_match('/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/', $color);
}

/*
 * Sanitize Hex Color
 */
function rafflepress_pro_sanitize_hex_color($color) {
	$color = sanitize_text_field($color); // Remove unexpected characters
	return rafflepress_pro_is_valid_hex_color($color) ? $color : ''; // Return color if valid, else empty string
}

/*
 * Save/Update Giveaway
 */

function rafflepress_pro_save_giveaway() {
	if ( check_ajax_referer( 'rafflepress_pro_save_giveaway' ) ) {


		// Validate
		$errors = array();
		// if(!is_email($_POST['product']['email'])){
		//     $errors['email'] = 'Please enter a valid email.';
		// }

		if ( ! empty( $errors ) ) {
			header( 'Content-Type: application/json' );
			header( 'Status: 400 Bad Request' );
			echo json_encode( $errors );
			exit();
		}

		$_POST = stripslashes_deep( $_POST );

		$timezone    = sanitize_text_field( $_POST['settings']['timezone'] );
		$starts      = sanitize_text_field( $_POST['settings']['starts'] );
		$ends        = sanitize_text_field( $_POST['settings']['ends'] );
		$starts_time = sanitize_text_field( $_POST['settings']['starts_time'] );
		$ends_time   = sanitize_text_field( $_POST['settings']['ends_time'] );

		//if (strpos($ends, "T") !== false) {
			//$ends = substr($ends, 0, strpos($ends, 'T'));
			$ends           = $ends . ' ' . $ends_time;
			$ends_timestamp = strtotime( $ends . ' ' . $timezone );
			$ends_utc       = gmdate( 'Y-m-d H:i:s', $ends_timestamp );
		//} else {
		//    $ends_utc =  $ends;
		//}

		//if (strpos($starts, "T") !== false) {
			//$starts = substr($starts, 0, strpos($starts, 'T'));
			$starts           = $starts . ' ' . $starts_time;
			$starts_timestamp = strtotime( $starts . ' ' . $timezone );
			$starts_utc       = gmdate( 'Y-m-d H:i:s', $starts_timestamp );
		//} else {
		//    $starts_utc =  $starts;
		//}

		global $wpdb;
		$tablename = $wpdb->prefix . 'rafflepress_giveaways';

		$settings = $_POST['settings'];

		$giveaway_name = sanitize_text_field( $_POST['giveaway_name'] );
		if( empty( $giveaway_name ) ){
			$giveaway_name = 'New Giveaway (ID#'.$_POST['giveaway_id'].')';
		}
		$giveaway_slug = sanitize_title( $_POST['giveaway_slug'] );

		array_walk_recursive( $settings, 'rafflepress_pro_convert_string_to_boolean' );

		if ( current_user_can('unfiltered_html') && current_user_can('administrator') ) {
			// Allow unfiltered HTML for admins with unfiltered_html capability.
			$settings = wp_json_encode( $settings );
		} else {
			// Sanitize HTML for all other users.
			$settings     = wp_json_encode( $settings );
			$settings_obj = json_decode( $settings );

			if ( ! empty( $settings_obj->prizes ) ) {
				foreach ( $settings_obj->prizes as $k => $v ) {
					if ( ! empty( $v->name ) ) {
						$settings_obj->prizes[ $k ]->name = wp_strip_all_tags( $v->name );
					}
					if ( ! empty( $v->description ) ) {
						$settings_obj->prizes[ $k ]->description = wp_kses_post( $v->description );
					}
					if ( ! empty( $v->image ) ) {
						$settings_obj->prizes[ $k ]->image = esc_url( $v->image );
					}
				}
			}

			if ( ! empty( $settings_obj->button_color) ) {
				$settings_obj->button_color = rafflepress_pro_sanitize_hex_color( $settings_obj->button_color );
			}

			if ( ! empty( $settings_obj->page_background_color) ) {
				$settings_obj->page_background_color = rafflepress_pro_sanitize_hex_color( $settings_obj->page_background_color );
			}

			if ( ! empty( $settings_obj->gdpr_consent_text ) ) {
				$settings_obj->gdpr_consent_text = wp_kses_post( $settings_obj->gdpr_consent_text );
			}

			$settings = wp_json_encode($settings_obj);
		}

		$status = '';
		if ( empty( $_POST['giveaway_id'] ) ) {

			// Insert
			$r           = $wpdb->insert(
				$tablename,
				array(
					'settings' => $settings,
					'starts'   => $starts_utc,
					'ends'     => $ends_utc,
				),
				array(
					'%s',
					'%s',
					'%s',
				)
			);
			$giveaway_id = $wpdb->insert_id;
			$status      = 'inserted';
		} else {
			$giveaway_id = absint( $_POST['giveaway_id'] );

			// check slug
			// see if a slug exists for this giveaway
			$sql             = "SELECT slug FROM $tablename WHERE id = %d";
			$safe_sql        = $wpdb->prepare( $sql, $giveaway_id );
			$this_slug_exist = $wpdb->get_var( $safe_sql );
			if ( ! empty( $giveaway_slug ) ) {
				if ( empty( $this_slug_exist ) || $this_slug_exist != $giveaway_slug ) {

					// check if slug exists first
					$sql        = "SELECT * FROM $tablename WHERE slug = %s AND id != %d";
					$safe_sql   = $wpdb->prepare( $sql, $giveaway_slug, $giveaway_id );
					$slug_exist = $wpdb->get_row( $safe_sql );

					if ( ! empty( $slug_exist ) ) {
						$response = array(
							'status' => 'error',
							'msg'    => __( 'Sorry the Page Permalink you assigned already exists. Please Choose a New Page Permalink under Settings > General', 'rafflepress-pro' ),
						);
						wp_send_json( $response, 500 );
					}

					// check wp posts table
					//if (!empty($giveaway_slug)) {
					$tableposts      = $wpdb->prefix . 'posts';
					$sql             = "SELECT * FROM $tableposts WHERE post_name = %s";
					$safe_sql        = $wpdb->prepare( $sql, $giveaway_slug );
					$post_slug_exist = $wpdb->get_row( $safe_sql );

					if ( ! empty( $post_slug_exist ) ) {
						$response = array(
							'status' => 'error',
							'msg'    => __( 'Sorry the Page Permalink you assigned already exists. Please Choose a New Page Permalink under Settings > General', 'rafflepress-pro' ),
						);
						wp_send_json( $response, 500 );
					}
					//}
				}
			}
			// Update
			$r      = $wpdb->update(
				$tablename,
				array(
					'name'     => $giveaway_name,
					'slug'     => $giveaway_slug,
					'settings' => $settings,
					'starts'   => $starts_utc,
					'ends'     => $ends_utc,
				),
				array( 'id' => $giveaway_id ),
				array(
					'%s',
					'%s',
					'%s',
					'%s',
					'%s',
				),
				array( '%d' )
			);
			$status = 'updated';
		}

		$response = array(
			'status' => $status,
			'id'     => $giveaway_id,
		);

		wp_send_json( $response );
	}
}
 

function rafflepress_pro_get_utc_offset() {
	if ( check_ajax_referer( 'rafflepress_pro_get_utc_offset' ) ) {
		$_POST = stripslashes_deep( $_POST );

		$timezone    = sanitize_text_field( $_POST['timezone'] );
		$starts      = sanitize_text_field( $_POST['starts'] );
		$ends        = sanitize_text_field( $_POST['ends'] );
		$starts_time = sanitize_text_field( $_POST['starts_time'] );
		$ends_time   = sanitize_text_field( $_POST['ends_time'] );

		//$starts = substr($starts, 0, strpos($starts, 'T'));
		$starts           = $starts . ' ' . $starts_time;
		$starts_timestamp = strtotime( $starts . ' ' . $timezone );
		$starts_utc       = gmdate( 'Y-m-d H:i:s', $starts_timestamp );

		//$ends = substr($ends, 0, strpos($ends, 'T'));
		$ends           = $ends . ' ' . $ends_time;
		$ends_timestamp = strtotime( $ends . ' ' . $timezone );
		$ends_utc       = gmdate( 'Y-m-d H:i:s', $ends_timestamp );

		// countdown status
		$countdown_status = '';
		if ( ! empty( $starts_utc ) && time() < strtotime( $starts_utc . ' UTC' ) ) {
			$countdown_status = __( 'Starts in', 'rafflepress-pro' ) . ' ' . human_time_diff( time(), $starts_timestamp );
		} elseif ( ! empty( $ends_utc ) && time() > strtotime( $ends_utc . ' UTC' ) ) {
			$countdown_status = __( 'Ended', 'rafflepress-pro' ) . ' ' . human_time_diff( time(), $ends_timestamp ) . ' ago';
		}

		$response = array(
			'starts_timestamp' => $starts_timestamp,
			'ends_timestamp'   => $ends_timestamp,
			'countdown_status' => $countdown_status,
		);

		wp_send_json( $response );
	}
}




/*
 * Save/Update Giveaways Publish
 */

function rafflepress_pro_save_publish() {
	if ( check_ajax_referer( 'rafflepress_pro_save_publish' ) ) {
		$_POST = stripslashes_deep( $_POST );

		global $wpdb;
		$tablename = $wpdb->prefix . 'rafflepress_giveaways';

		$active = 1;
		if ( empty( $_POST['giveaway_active'] ) || $_POST['giveaway_active'] == 'false' ) {
			$active = 0;
		}

		$status = '';
		if ( ! empty( $_POST['giveaway_id'] ) ) {
			$giveaway_id = $_POST['giveaway_id'];
			// Update
			$r = $wpdb->update(
				$tablename,
				array(
					'active' => $active,
					//'show_winners' => $show_winners,
				),
				array( 'id' => $giveaway_id ),
				array(
					'%d',
					//'%d'

				),
				array( '%d' )
			);
			$status = 'updated';
		}

		$response = array(
			'status' => $status,
			'id'     => $giveaway_id,
		);

		wp_send_json( $response );
	}
}


/*
 * Save/Update Giveaways Template
 */

function rafflepress_pro_save_template() {
	if ( check_ajax_referer( 'rafflepress_pro_save_template' ) ) {
		$_POST = stripslashes_deep( $_POST );

		global $wpdb;
		$tablename = $wpdb->prefix . 'rafflepress_giveaways';

		$status      = '';
		$giveaway_id = null;

		// get app settings
		$rafflepress_settings = get_option( 'rafflepress_settings' );
		if ( ! empty( $rafflepress_settings ) ) {
			$rafflepress_settings = json_decode( $rafflepress_settings );
			$timezone             = $rafflepress_settings->default_timezone;
		}

		if ( empty( absint( $_POST['giveaway']['id'] ) ) ) {
			$starts = gmdate( 'Y-m-d H:i:s', strtotime( ' + 24 hours' ) );
			$ends   = gmdate( 'Y-m-d H:i:s', strtotime( ' + 14 days' ) );

			$giveaway_template_id = sanitize_text_field( $_POST['giveaway']['giveawaytemplate_id'] );
			if ( $giveaway_template_id == 'basic_giveaway' ) {
				require_once RAFFLEPRESS_PRO_PLUGIN_PATH . 'resources/giveaway-templates/basic-giveaway.php';
				$settings           = json_decode( $rafflepress_basic_giveaway );
				$settings->starts   = '';
				$settings->ends     = '';
				$settings->timezone = $timezone;
				$settings           = wp_json_encode( $settings );
			}

			// Insert
			$r = $wpdb->insert(
				$tablename,
				array(
					'name'                => sanitize_text_field( $_POST['giveaway']['name'] ),
					'giveawaytemplate_id' => $giveaway_template_id,
					'starts'              => $starts,
					'ends'                => $ends,
					'settings'            => $settings,
					'uuid'                => wp_generate_uuid4(),

				),
				array(
					'%s',
					'%s',
					'%s',
					'%s',
					'%s',
					'%s',
				)
			);
			if ( $r ) {
				$giveaway_id = absint( $wpdb->insert_id );
				// get giveaway
				$tablename = $wpdb->prefix . 'rafflepress_giveaways';
				$sql       = "SELECT * FROM $tablename WHERE id = %d";
				$safe_sql  = $wpdb->prepare( $sql, $giveaway_id );
				$giveaway  = $wpdb->get_row( $safe_sql );

				$status = 'inserted';

				$response = array(
					'status'   => $status,
					'id'       => $giveaway_id,
					'giveaway' => $giveaway,
				);

				wp_send_json( $response );
			} else {
				$status = 'error';
			}
		} else {
			$giveaway_id = absint( $_POST['giveaway']['id'] );

			// Update
			$r = $wpdb->update(
				$tablename,
				array(
					'name'                => sanitize_text_field( $_POST['giveaway']['name'] ),
					'giveawaytemplate_id' => sanitize_text_field( $_POST['giveaway']['giveawaytemplate_id'] ),
				),
				array( 'id' => $giveaway_id ),
				array(
					'%s',
					'%s',

				),
				array( '%d' )
			);
			$status = 'updated';
		}

		$response = array(
			'status' => $status,
			'id'     => $giveaway_id,
		);

		wp_send_json( $response );
	}
}


function rafflepress_pro_get_automation_tool_list(){
		
	if ( check_ajax_referer( 'rafflepress_pro_get_automation_tool_list' ) ) {
		
		$am_plugins  = array(
			'uncanny-automator/uncanny-automator.php' => 'uncanny-automator',
			'uncanny-automator-pro/uncanny-automator-pro.php'  => 'uncanny-automator-pro',
		);
		$all_plugins = get_plugins();

		$response = array();

		foreach ( $am_plugins as $slug => $label ) {
			if ( array_key_exists( $slug, $all_plugins ) ) {
				if ( is_plugin_active( $slug ) ) {
					$response[ $label ] = array(
						'label'  => __( 'Active', 'rafflepress-pro' ),
						'status' => 1,
					);
				} else {
					$response[ $label ] = array(
						'label'  => __( 'Inactive', 'rafflepress-pro' ),
						'status' => 2,
					);
				}
			} else {
				$response[ $label ] = array(
					'label'  => __( 'Not Installed', 'rafflepress-pro' ),
					'status' => 0,
				);
			}
		}

		wp_send_json( $response );
	}
	
}