<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) .
	'/AiSales/AiSalesPostgresIntegrationTest.php';

final class UpdateTableIntegrationTest extends TestCase
{
	private static $connection;

	public static function setUpBeforeClass(): void
	{
		$config = AiSalesPostgresIntegrationTest::validateTestDatabaseConfig(
			getenv()
		);

		$connectionParts = [];

		foreach ($config as $key => $value) {
			$connectionParts[] = $key . '=' .
				AiSalesPostgresIntegrationTest::escapeConnectionValue(
					(string)$value
				);
		}

		self::$connection = pg_connect(
			implode(' ', $connectionParts),
			PGSQL_CONNECT_FORCE_NEW
		);

		self::assertNotFalse(self::$connection);

		$result = pg_query(
			self::$connection,
			'SELECT current_database()'
		);

		self::assertNotFalse($result);

		self::assertSame(
			'allstockcontrol_test',
			pg_fetch_result($result, 0, 0)
		);

		$result = pg_query(
			self::$connection,
			"CREATE TEMP TABLE update_table_test (
				id INTEGER PRIMARY KEY,
				name TEXT NOT NULL,
				status TEXT NOT NULL,
				updated_at TIMESTAMP NOT NULL
			)"
		);

		self::assertNotFalse($result);
	}

	protected function setUp(): void
	{
		$GLOBALS['sql'] = self::$connection;

		$result = pg_query(
			self::$connection,
			"TRUNCATE pg_temp.update_table_test;

			INSERT INTO pg_temp.update_table_test
				(id, name, status, updated_at)
			VALUES
				(1, 'Original', 'PENDING', '2000-01-01'),
				(2, 'Second', 'PENDING', '2000-01-01');"
		);

		$this->assertNotFalse($result);
	}

	public static function tearDownAfterClass(): void
	{
		if (self::$connection) {
			if (($GLOBALS['sql'] ?? null) === self::$connection) {
				unset($GLOBALS['sql']);
			}

			pg_close(self::$connection);
		}
	}

	private function findRow(int $id): array
	{
		$result = pg_query_params(
			self::$connection,
			'SELECT * FROM pg_temp.update_table_test
			 WHERE id = $1',
			[$id]
		);

		$this->assertNotFalse($result);

		$row = pg_fetch_assoc($result);

		$this->assertIsArray($row);

		return $row;
	}

	public function testConventionalUpdateRemainsCompatible(): void
	{
		$result = update_table(
			'pg_temp.update_table_test',
			[
				'name' => "Updated name"
			],
			[
				'id' => 1
			],
			[
				'return_type' => 'array'
			]
		);

		$this->assertTrue($result['success']);
		$this->assertSame(1, $result['count']);

		$this->assertSame(
			'Updated name',
			$this->findRow(1)['name']
		);

		$this->assertSame(
			'Second',
			$this->findRow(2)['name']
		);
	}

	public function testCurrentTimestampExpression(): void
	{
		$result = update_table(
			'pg_temp.update_table_test',
			[
				'updated_at' => [
					'expression' => 'CURRENT_TIMESTAMP'
				]
			],
			[
				'id' => 1
			],
			[
				'return_type' => 'array'
			]
		);

		$this->assertTrue($result['success']);
		$this->assertSame(1, $result['count']);

		$row = $this->findRow(1);

		$this->assertNotSame(
			'2000-01-01 00:00:00',
			$row['updated_at']
		);

		$this->assertEqualsWithDelta(
			time(),
			strtotime($row['updated_at']),
			5
		);
	}

	public function testRawConditionWithNotExists(): void
	{
		$where = [
			'id' => 1,
			'status' => 'PENDING',
			'RAW' => "NOT EXISTS (
				SELECT 1
				FROM pg_temp.update_table_test
				WHERE id = 2
				AND status = 'BLOCKING'
			)"
		];

		$result = update_table(
			'pg_temp.update_table_test',
			[
				'name' => 'Allowed'
			],
			$where,
			[
				'return_type' => 'array'
			]
		);

		$this->assertTrue($result['success']);
		$this->assertSame(1, $result['count']);

		$this->assertSame(
			'Allowed',
			$this->findRow(1)['name']
		);

		$this->assertNotFalse(pg_query(
			self::$connection,
			"UPDATE pg_temp.update_table_test
			 SET status = 'BLOCKING'
			 WHERE id = 2"
		));

		$result = update_table(
			'pg_temp.update_table_test',
			[
				'name' => 'Must not update'
			],
			$where,
			[
				'return_type' => 'array'
			]
		);

		$this->assertFalse($result['success']);
		$this->assertSame(0, $result['count']);

		$this->assertSame(
			'Allowed',
			$this->findRow(1)['name']
		);
	}

	public function testRejectsRawAsOnlyCondition(): void
	{
		$result = update_table(
			'pg_temp.update_table_test',
			[
				'name' => 'Must not update'
			],
			[
				'RAW' => '1 = 1'
			],
			[
				'return_type' => 'array'
			]
		);

		$this->assertFalse($result['success']);
		$this->assertSame(0, $result['count']);

		$this->assertSame(
			'Invalid RAW update condition',
			$result['message']
		);

		$this->assertSame(
			'Original',
			$this->findRow(1)['name']
		);

		$this->assertSame(
			'Second',
			$this->findRow(2)['name']
		);
	}

	public function testRejectsUnsupportedSqlExpression(): void
	{
		$result = update_table(
			'pg_temp.update_table_test',
			[
				'updated_at' => [
					'expression' => 'NOW()'
				]
			],
			[
				'id' => 1
			],
			[
				'return_type' => 'array'
			]
		);

		$this->assertFalse($result['success']);
		$this->assertSame(0, $result['count']);

		$this->assertSame(
			'Unsupported SQL expression',
			$result['message']
		);

		$this->assertSame(
			'2000-01-01 00:00:00',
			$this->findRow(1)['updated_at']
		);
	}
}