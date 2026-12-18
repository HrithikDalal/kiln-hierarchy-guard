<?php
/**
 * The newest-records list's one merge, without the database.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Recent_Records;
use PHPUnit\Framework\TestCase;

/**
 * @covers \KilnHierarchyGuard\Recent_Records::merge
 */
final class RecentRecordsMergeTest extends TestCase {

	/**
	 * A list, the IDs added and deleted, the cap, and the list it becomes.
	 *
	 * @return array<string,array<int,mixed>>
	 */
	public static function merges(): array {
		return [
			'added go first, the cap keeps the newest'    => [
				[
					'ids'  => [ 5, 3 ],
					'more' => false,
				],
				[ 7 ],
				[],
				2,
				[
					'ids'  => [ 7, 5 ],
					'more' => true,
				],
			],
			'deleted leave before the cap is applied'     => [
				[
					'ids'  => [ 9, 8, 7 ],
					'more' => true,
				],
				[ 10 ],
				[ 9 ],
				3,
				[
					'ids'  => [ 10, 8, 7 ],
					'more' => true,
				],
			],
			'a list out of order comes back newest first' => [
				[
					'ids'  => [ 1, 3 ],
					'more' => false,
				],
				[],
				[],
				5,
				[
					'ids'  => [ 3, 1 ],
					'more' => false,
				],
			],
			'repeats are one, IDs as numbers'             => [
				[
					'ids'  => [ '4', '2' ],
					'more' => false,
				],
				[ 4, '6' ],
				[],
				5,
				[
					'ids'  => [ 6, 4, 2 ],
					'more' => false,
				],
			],
			'older entries left out stay known'           => [
				[
					'ids'  => [ 2 ],
					'more' => true,
				],
				[],
				[ 2 ],
				3,
				[
					'ids'  => [],
					'more' => true,
				],
			],
			'a deleted ID never joins'                    => [
				[
					'ids'  => [ 1 ],
					'more' => false,
				],
				[ 2 ],
				[ 2 ],
				3,
				[
					'ids'  => [ 1 ],
					'more' => false,
				],
			],
			'no list yet'                                 => [
				[],
				[ 8, 9 ],
				[],
				3,
				[
					'ids'  => [ 9, 8 ],
					'more' => false,
				],
			],
			'exactly the cap is not more'                 => [
				[
					'ids'  => [ 2, 1 ],
					'more' => false,
				],
				[ 3 ],
				[],
				3,
				[
					'ids'  => [ 3, 2, 1 ],
					'more' => false,
				],
			],
		];
	}

	/**
	 * @dataProvider merges
	 *
	 * @param array<string,mixed>        $stored   The list as stored.
	 * @param array<int,int|string>      $added    Meta IDs added.
	 * @param array<int,int|string>      $gone     Meta IDs deleted.
	 * @param int                        $cap      Most IDs kept.
	 * @param array{ids:int[],more:bool} $expected The list it becomes.
	 */
	public function test_one_merge_serves_every_write_of_the_list( array $stored, array $added, array $gone, int $cap, array $expected ): void {
		$this->assertSame( $expected, Recent_Records::merge( $stored, $added, $gone, $cap ) );
	}
}
