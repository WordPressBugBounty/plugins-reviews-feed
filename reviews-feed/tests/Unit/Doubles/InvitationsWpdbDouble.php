<?php

namespace SmashBalloon\Reviews\Tests\Unit\Doubles;

/**
 * `wpdb` double for the Review Invitations review-round tests (SBR-157).
 *
 * Records every write and answers reads from fields the test sets, so a test can
 * say "the UPDATE matched no row" or "the index spans one column" without a database.
 */
class InvitationsWpdbDouble
{
	/** @var string */
	/** @var array<int, string> */
	public $opted_out_hashes = array();

	/** @var string */
	public $last_get_var_sql = '';

	public $prefix = 'wp_';

	/** @var string */
	public $options = 'wp_options';

	/** @var string */
	public $last_error = '';

	/** @var int */
	public $insert_id = 0;

	/** @var array<int, string> SQL passed to query(). */
	public $queries = array();

	/** @var array<int, mixed> Answers for query(), in order; 0 once exhausted. */
	public $query_returns = array();

	/** @var mixed Return value of insert(). */
	public $insert_return = 1;

	/** @var array<int, array{0: string, 1: array<string, mixed>}> Every insert(), in order. */
	public $inserts = array();

	/** @var string last_error set by insert(). */
	public $insert_error = '';

	/** @var array<int, bool> Arguments of suppress_errors(), in order. */
	public $suppress_calls = array();

	/** @var bool */
	private $suppressing = false;

	/** @var array<int, array{table: string, data: array<string, mixed>, where: array<string, mixed>}> */
	public $updates = array();

	/** @var array<int, int> Answers for update(), in order; 1 once exhausted. */
	public $update_returns = array();

	/** @var array<int, array<string, mixed>> Rows for any SELECT through get_results(). */
	public $rows = array();

	/** @var int Rows SHOW INDEX reports for the index asked about. */
	public $index_columns = 2;

	/** @var bool */
	public $tables_exist = true;

	/** @var array<int, string> Columns SHOW COLUMNS reports missing; any other column exists. */
	public $missing_columns = array();

	/** @var int|null MAX of the stored `sbr-invitations-{id}` review ids (InvitationsTableRoutine). */
	public $max_review_id = null;

	/** @var string|null `date` of the stored submission row get_var() is asked for (ReviewFormEndpoint). */
	public $stored_review_date = null;

	/** @var int|null MAX(id) of the invitations table. */
	public $max_invitation_id = null;

	/** @var array<int, string> Full table names SHOW TABLES reports missing even when tables_exist. */
	public $missing_tables = array();

	/** @var array<string, mixed>|null What get_row() answers. */
	public $row = null;

	/** @var string SQL of the last get_results() call. */
	public $last_get_results_sql = '';

	/** @var array<int, mixed> Arguments of the last prepare() call. */
	public $last_args = array();

	/**
	 * @param string $text
	 *
	 * @return string
	 */
	public function esc_like($text)
	{
		return addcslashes((string) $text, '_%\\');
	}

	/**
	 * @param string $sql
	 * @param mixed  ...$args
	 *
	 * @return string
	 */
	public function prepare($sql, ...$args)
	{
		$this->last_args = $args;

		return $sql . ' /* ' . json_encode($args) . ' */';
	}

	/**
	 * @param string $sql
	 *
	 * @return mixed
	 */
	public function query($sql)
	{
		$this->queries[] = $sql;

		return count($this->query_returns) > 0 ? array_shift($this->query_returns) : 0;
	}

	/**
	 * @param string               $table
	 * @param array<string, mixed> $data
	 *
	 * @return mixed
	 */
	public function insert($table, $data)
	{
		$this->inserts[]  = array( $table, $data );
		$this->last_error = $this->insert_error;

		return $this->insert_return;
	}

	/**
	 * @param bool $suppress
	 *
	 * @return bool The previous setting.
	 */
	public function suppress_errors($suppress = true)
	{
		$this->suppress_calls[] = (bool) $suppress;
		$previous               = $this->suppressing;
		$this->suppressing      = (bool) $suppress;

		return $previous;
	}

	/**
	 * @param string               $table
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $where
	 *
	 * @return int
	 */
	public function update($table, $data, $where)
	{
		$this->updates[] = array(
			'table' => $table,
			'data'  => $data,
			'where' => $where,
		);

		return count($this->update_returns) > 0 ? array_shift($this->update_returns) : 1;
	}

	/**
	 * @param string $sql
	 * @param string $output
	 *
	 * @return array<int, mixed>
	 */
	public function get_results($sql, $output = 'OBJECT')
	{
		$this->last_get_results_sql = $sql;

		if (strpos($sql, 'SHOW INDEX') !== false) {
			return array_fill(0, $this->index_columns, (object) array( 'Key_name' => 'uniq_invite' ));
		}

		return $this->rows;
	}

	/**
	 * @param string $sql
	 *
	 * @return mixed
	 */
	public function get_var($sql)
	{
		$this->last_get_var_sql = $sql;

		if (strpos($sql, 'SHOW TABLES') !== false) {
			return $this->tables_exist && ! in_array($this->last_args[0] ?? '', $this->missing_tables, true) ? ( $this->last_args[0] ?? null ) : null;
		}

		if (strpos($sql, 'SHOW COLUMNS') !== false) {
			$column = (string) ( $this->last_args[0] ?? '' );

			return $this->tables_exist && ! in_array($column, $this->missing_columns, true) ? ( $column !== '' ? $column : 'form_token_hash' ) : null;
		}

		if (strpos($sql, 'SUBSTRING(submission_id') !== false) {
			return $this->max_review_id;
		}

		if (strpos($sql, 'SELECT date FROM') !== false) {
			return $this->stored_review_date;
		}

		if (strpos($sql, 'SELECT MAX(id)') !== false) {
			return $this->max_invitation_id;
		}

		// InvitationsData::has_opted_out(): the hashes a test says are unsubscribed.
		if (strpos($sql, 'invitation_optouts WHERE email_hash') !== false) {
			return in_array($this->last_args[0] ?? '', $this->opted_out_hashes, true) ? 1 : null;
		}

		return null;
	}

	/**
	 * @param string $sql
	 * @param string $output
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_row($sql, $output = 'OBJECT')
	{
		return $this->row;
	}

	/**
	 * @return string
	 */
	public function get_charset_collate()
	{
		return '';
	}
}
