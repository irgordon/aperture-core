<?php
/**
 * Owner assignment lists.
 *
 * @package ApertureCore
 */

namespace ApertureCore\WordPress;

/** Read one bounded page per displayed project. */
final class Memberships {
	/**
	 * Fetch members and exclude candidates assigned on any page.
	 *
	 * @param Database       $db Studio connection.
	 * @param array<int,int> $pages Member page by visible project ID.
	 * @param array<int,int> $candidates Candidate user IDs.
	 * @throws \RuntimeException Invalid membership batch.
	 * @return array<int,array{members:list<array<string,string>>,assigned:array<int,true>}>
	 */
	public static function read( Database $db, array $pages, array $candidates ): array {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb || count( $pages ) > Workspace::PAGE_SIZE || count( $candidates ) > 100 ) {
			throw new \RuntimeException( 'membership' );
		}
		if ( ! $pages ) {
			return array();
		}
		$table  = $db->prefix . 'project_members';
		$limit  = Workspace::PAGE_SIZE;
		$groups = array();
		$args   = array();
		$parts  = array();
		foreach ( $pages as $id => $page ) {
			if ( $id < 1 || $page < 1 || $page > 1000000 ) {
				throw new \RuntimeException( 'membership' );
			}
			$groups[ (int) $id ] = array(
				'members'  => array(),
				'assigned' => array(),
			);
			$parts[]             = '(SELECT project_id,user_id FROM %i WHERE project_id=%d ORDER BY user_id LIMIT %d OFFSET %d)';
			array_push( $args, $table, $id, $limit + 1, ( $page - 1 ) * $limit );
		}
		$args[]  = $wpdb->users;
		$members = $db->rows(
			'SELECT m.project_id,m.user_id,u.display_name FROM (' . implode( ' UNION ALL ', $parts ) . ') m LEFT JOIN %i u ON u.ID=m.user_id ORDER BY m.project_id,m.user_id',
			...$args
		);
		foreach ( $members as $member ) {
			$project = (int) $member['project_id'];
			if ( ! isset( $groups[ $project ] ) ) {
				throw new \RuntimeException( 'membership' );
			}
			$groups[ $project ]['members'][] = $member;
		}
		if ( ! $candidates ) {
			return $groups;
		}
		$projects = array_keys( $pages );
		$ids      = implode( ',', array_fill( 0, count( $projects ), '%d' ) );
		$users    = implode( ',', array_fill( 0, count( $candidates ), '%d' ) );
		$assigned = $db->rows(
			'SELECT project_id,user_id FROM %i WHERE project_id IN (' . $ids . ') AND user_id IN (' . $users . ') LIMIT %d',
			$table,
			...array_merge( $projects, $candidates, array( count( $projects ) * count( $candidates ) ) )
		);
		foreach ( $assigned as $row ) {
			$project = (int) $row['project_id'];
			if ( ! isset( $groups[ $project ] ) ) {
				throw new \RuntimeException( 'membership' );
			}
			$groups[ $project ]['assigned'][ (int) $row['user_id'] ] = true;
		}
		return $groups;
	}
}
