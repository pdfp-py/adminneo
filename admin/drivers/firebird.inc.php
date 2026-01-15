<?php

namespace AdminNeo;

Drivers::add("firebird", "Firebird", ["Firebird", "PDO_Firebird"]);

if (isset($_GET["firebird"])) {
	define("AdminNeo\DRIVER", "firebird");
	define("AdminNeo\DIALECT", "firebird");

	if (extension_loaded("interbase") && $_GET["ext"] != "pdo") {
		define("AdminNeo\DRIVER_EXTENSION", "Firebird");

		class FirebirdConnection extends Connection
		{
			public $timeout = 0;
			private $connection = false;
			private $connectionString;

			public function open(string $server, string $username, string $password): bool
			{
				$db = Admin::get()->getDatabase();
				set_error_handler(function ($errno, $error) {
					if (ini_bool("html_errors")) {
						$error = html_entity_decode(strip_tags($error));
					}
					$error = preg_replace('~^[^:]*: ~', '', $error);
					$this->error = $error;
				});

				$this->connectionString = trim($server) . ($db ? ':' . $db : '');

				$this->connection = @ibase_connect($this->connectionString, $username, $password, 'UTF8');

				restore_error_handler();

				if ($this->connection) {
					$this->version = $this->getValue("SELECT rdb\$get_context('SYSTEM', 'ENGINE_VERSION') FROM rdb\$database");
				}

				return (bool) $this->connection;
			}

			public function quote(string $string): string
			{
				return "'" . str_replace("'", "''", $string) . "'";
			}

			public function formatValue(?string $value, array $field): ?string
			{
				return parent::formatValue($value, $field);
			}

			public function selectDatabase(string $name): bool
			{
				[$server, $username, $password] = Admin::get()->getCredentials();
				$this->connection = @ibase_connect($server . ':' . $name, $username, $password, 'UTF8');
				return (bool) $this->connection;
			}

			public function close(): void
			{
				if ($this->connection) {
					@ibase_close($this->connection);
					$this->connection = false;
				}
			}

			public function query(string $query, bool $unbuffered = false)
			{
				if (!$this->connection) {
					$this->error = "Invalid connection.";
					return false;
				}

				$result = @ibase_query($this->connection, $query);
				$this->error = "";

				if ($result === false) {
					$this->error = ibase_errmsg();
					return false;
				}
				if ($result === true) {
					$this->affectedRows = ibase_affected_rows($this->connection);
					return true;
				} else {
					return new FirebirdResult($result);
				}
			}

			public function getValue(string $query, int $fieldIndex = 0)
			{
				$result = $this->query($query);
				return is_object($result) ? $result->fetchValue($fieldIndex) : false;
			}

			public function warnings(): ?string
			{
				return null;
			}
		}

		class FirebirdResult extends Result
		{
			private $resource;
			private $offset = 0;

			public function __construct($resource)
			{
				$numRows = 0;
				if (is_resource($resource)) {
					while (@ibase_fetch_assoc($resource))
						$numRows++;
					@ibase_free_result($resource);
				}
				parent::__construct($numRows);
				$this->resource = $resource;
				ibase_free_result($resource);
			}

			public function fetchAssoc()
			{
				return ibase_fetch_assoc($this->resource);
			}

			public function fetchRow()
			{
				return ibase_fetch_row($this->resource);
			}

			public function fetchValue(int $fieldIndex)
			{
				$row = $this->fetchRow();
				return $row ? $row[$fieldIndex] : false;
			}

			public function fetchField()
			{
				return false;
			}
		}

	} elseif (extension_loaded("pdo_firebird")) {
		define("AdminNeo\DRIVER_EXTENSION", "PDO_Firebird");
		class FirebirdConnection extends PdoConnection
		{
			public $timeout = 0;

			public function open(string $server, string $username, string $password): bool
			{
				$db = Admin::get()->getDatabase();
				if (!$db || $db == "") {
					return false;
				}
				$dsn = "firebird:dbname=" . trim($server) . ($db ? ":$db" : "");
				if (!$this->dsn($dsn, $username, $password)) {
					return false;
				}

				$this->version = $this->getValue("SELECT rdb\$get_context('SYSTEM', 'ENGINE_VERSION') FROM rdb\$database");
				return true;
			}

			public function selectDatabase(string $name): bool
			{
				return true;
			}

			public function query(string $query, bool $unbuffered = false)
			{
				return parent::query($query, $unbuffered);
			}

			public function warnings(): ?string
			{
				return null;
			}

			public function close(): void
			{
			}
		}
	}

	class FirebirdDriver extends Driver
	{
		protected function __construct(Connection $connection, $admin)
		{
			parent::__construct($connection, $admin);

			$this->types = [
				lang('Numbers') => [
					"SMALLINT" => 5,
					"INTEGER" => 10,
					"BIGINT" => 19,
					"FLOAT" => 7,
					"DOUBLE PRECISION" => 16,
					"DECIMAL" => 0,
					"NUMERIC" => 0,
				],
				lang('Date and time') => [
					"DATE" => 13,
					"TIME" => 17,
					"TIMESTAMP" => 20,
				],
				lang('Strings') => [
					"CHAR" => 0,
					"VARCHAR" => 0,
					"BLOB SUB_TYPE 1" => 0,
				],
				lang('Binary') => [
					"BLOB SUB_TYPE 0" => 0,
				],
			];

			$this->operators = [
				"=",
				"<",
				">",
				"<=",
				">=",
				"<>",
				"!=",
				"LIKE",
				"NOT LIKE",
				"STARTING",
				"CONTAINING",
				"IN",
				"NOT IN",
				"IS NULL",
				"IS NOT NULL",
			];

			$this->likeOperator = "LIKE";
			$this->regexpOperator = null;

			$this->functions = [
				"CHAR_LENGTH",
				"LOWER",
				"UPPER",
				"ROUND",
				"CAST",
				"GEN_ID",
				"UUID_TO_CHAR",
			];
			$this->grouping = [
				"SUM",
				"MIN",
				"MAX",
				"AVG",
				"COUNT",
				"COUNT DISTINCT",
			];

			$this->editFunctions = [
				[
					"char" => "MD5",
					"date|time" => "CURRENT_TIMESTAMP",
				],
				[
					number_type() => "+/-",
					"date|time" => "+ interval/- interval",
					"char|text" => "||",
				]
			];

			$this->systemDatabases = [];
			$this->systemSchemas = [];
		}

		public function getInsertReturningSql(string $table): string
		{
			$autoIncrement = array_filter(fields($table), function ($field) {
				return $field['auto_increment'] ?? false;
			});
			return count($autoIncrement) == 1 ? " RETURNING " . idf_escape(key($autoIncrement)) : "";
		}

		public function insertUpdate(string $table, array $records, array $primary): bool
		{
			foreach ($records as $record) {
				$update = [];
				$where = [];
				foreach ($record as $key => $val) {
					$update[] = "$key = $val";
					if (isset($primary[idf_unescape($key)])) {
						$where[] = "$key = $val";
					}
				}
				if (
					!(($where && queries("UPDATE " . table($table) . " SET " . implode(", ", $update) . " WHERE " . implode(" AND ", $where)) && Connection::get()->getAffectedRows())
						|| queries("INSERT INTO " . table($table) . " (" . implode(", ", array_keys($record)) . ") VALUES (" . implode(", ", $record) . ")")
					)
				) {
					return false;
				}
			}
			return true;
		}

		public function slowQuery(string $query, int $timeout): ?string
		{
			return $query;
		}

		public function convertSearch(string $idf, array $where, array $field): string
		{
			$textTypes = "char|varchar|text|blob";
			if (strpos($where["op"], "LIKE") === false) {
				$textTypes .= "|date|time|timestamp|" . number_type();
			}
			return (preg_match("~$textTypes~i", $field["type"]) ? $idf : "CAST($idf AS VARCHAR(255))");
		}

		public function quoteBinary(string $string): string
		{
			return "x'" . bin2hex($string) . "'";
		}

		public function warnings(): ?string
		{
			return null;
		}

		public function tableHelp(string $name, bool $isView = false): ?string
		{
			return null;
		}

		public function supportsIndex(array $tableStatus): bool
		{
			return strtoupper($tableStatus["Engine"] ?? "") !== "VIEW";
		}

		public function hasCStyleEscapes(): bool
		{
			return false;
		}
	}


	function create_driver(Connection $connection): Driver
	{
		return FirebirdDriver::create($connection, Admin::get());
	}

	function idf_escape($idf)
	{
		return '"' . str_replace('"', '""', $idf) . '"';
	}

	function table($idf)
	{
		return idf_escape($idf);
	}

	function connect(bool $primary = false, ?string &$error = null): ?Connection
	{
		$connection = $primary ? FirebirdConnection::create() : FirebirdConnection::createSecondary();
		[$server, $username, $password] = Admin::get()->getCredentials();

		$result = $connection->openPasswordless($server, $username, $password, false);

		$errors = [];
		if (!$result) {
			$errors[] = $connection->getError();
			$error = implode("\n", $errors);
			return null;
		}

		return $connection;
	}

	function get_databases()
	{
		return [];
	}

	function limit($query, $where, ?int $limit, $offset = 0, $separator = " ")
	{
		return " $query$where" . ($limit !== null ? $separator . "ROWS " . (($offset > 0 ? ($offset + 1) . " TO " . ($offset + $limit) : $limit)) : "");
	}

	function limit1($table, $query, $where, $separator = "\n")
	{
		return (preg_match('~^INTO~', $query)
			? limit($query, $where, 1, 0, $separator)
			: " $query" . $where . $separator . "ROWS 1"
		);
	}

	function db_collation($db, $collations)
	{
		return null;
	}

	function logged_user()
	{
		return Connection::get()->getValue("SELECT CURRENT_USER FROM RDB\$DATABASE");
	}

	function tables_list()
	{
		return get_key_vals("SELECT trim(rdb\$relation_name), CASE WHEN rdb\$view_source IS NULL THEN 'TABLE' ELSE 'VIEW' END
FROM rdb\$relations
WHERE (rdb\$system_flag IS NULL OR rdb\$system_flag = 0)
ORDER BY rdb\$relation_name");
	}

	function count_tables($databases)
	{
		$return = [];
		foreach ($databases as $db) {
			if (Connection::get()->selectDatabase($db)) {
				$return[$db] = count(tables_list());
			}
		}
		return $return;
	}

	function table_status($name = "")
	{
		$return = [];
		$sql = "SELECT trim(rdb\$relation_name) AS \"Name\",
			CASE WHEN rdb\$view_blr IS NULL THEN 'TABLE' ELSE 'VIEW' END AS \"Engine\",
			NULL AS \"Data_length\",
			NULL AS \"Index_length\",
			rdb\$description AS \"Comment\",
			NULL AS \"Oid\",
			NULL AS \"Rows\",
			NULL AS nspname
		FROM rdb\$relations
		WHERE (rdb\$system_flag IS NULL OR rdb\$system_flag = 0)" . ($name != "" ? " AND rdb\$relation_name = " . q($name) : "") . "
		ORDER BY rdb\$relation_name";
		foreach (get_rows($sql) as $row) {
			$return[trim($row["Name"])] = $row;
		}
		if ($name != "") {
			return $return[$name] ?? ["Name" => $name];
		} else {
			return $return;
		}
	}

	function is_view($table_status)
	{
		return (strtoupper($table_status["Engine"]) === "VIEW");
	}

	function fk_support($table_status)
	{
		return true;
	}

	function fields($table)
	{
		$return = [];
		foreach (get_rows("SELECT 
    TRIM(rf.RDB\$FIELD_NAME) AS \"field\",
	CASE f.RDB\$FIELD_TYPE
        WHEN 7 THEN 'SMALLINT'
        WHEN 8 THEN 'INTEGER'
        WHEN 10 THEN 'FLOAT'
        WHEN 12 THEN 'DATE'
        WHEN 13 THEN 'TIME'
        WHEN 14 THEN 'CHAR'
        WHEN 16 THEN 'BIGINT'
        WHEN 27 THEN 'DOUBLE PRECISION'
        WHEN 35 THEN 'TIMESTAMP'
        WHEN 37 THEN 'VARCHAR'
        WHEN 261 THEN 'BLOB'
        ELSE 'UNKNOWN'
    END AS \"type\",
    CASE f.RDB\$FIELD_TYPE
        WHEN 7 THEN 'SMALLINT'
        WHEN 8 THEN 'INTEGER'
        WHEN 10 THEN 'FLOAT'
        WHEN 12 THEN 'DATE'
        WHEN 13 THEN 'TIME'
        WHEN 14 THEN 'CHAR(' || f.RDB\$FIELD_LENGTH || ')'
        WHEN 16 THEN 'BIGINT'
        WHEN 27 THEN 'DOUBLE PRECISION'
        WHEN 35 THEN 'TIMESTAMP'
        WHEN 37 THEN 'VARCHAR(' || f.RDB\$FIELD_LENGTH || ')'
        WHEN 261 THEN 'BLOB'
        ELSE 'UNKNOWN'
    END AS \"full_type\",
	f.RDB\$FIELD_LENGTH as \"length\",
    rf.RDB\$DEFAULT_SOURCE AS \"default\",
    COALESCE(rf.RDB\$NULL_FLAG, 0) AS \"not_null\",
    rf.RDB\$DESCRIPTION AS \"comment\",
    rf.RDB\$IDENTITY_TYPE AS \"attidentity\",
    f.RDB\$COMPUTED_SOURCE AS \"attgenerated\"
FROM RDB\$RELATION_FIELDS rf
JOIN RDB\$FIELDS f ON rf.RDB\$FIELD_SOURCE = f.RDB\$FIELD_NAME
WHERE rf.RDB\$RELATION_NAME = " . q($table) . "
ORDER BY rf.RDB\$FIELD_POSITION") as $row) {
			$row["type"] = "UNKNOWN";
			$row["null"] = !($row["not_null"]);
			$row["auto_increment"] = false;
			$row["privileges"] = ["insert" => 1, "select" => 1, "update" => 1, "where" => 1, "order" => 1];
			$return[trim($row["field"])] = $row;
		}
		return $return;
	}

	function indexes(string $table, ?Connection $connection = null): array
	{
		if (!is_object($connection)) {
			$connection = Connection::get();
		}
		$return = [];
		foreach (get_rows("SELECT 
    TRIM(i.RDB\$INDEX_NAME) AS \"relname\",
    i.RDB\$UNIQUE_FLAG AS \"indisunique\",
    CASE WHEN rc.RDB\$CONSTRAINT_TYPE = 'PRIMARY KEY' THEN 1 ELSE 0 END AS \"indisprimary\",
    s.RDB\$FIELD_NAME AS \"column_name\",
    s.RDB\$FIELD_POSITION AS \"indkey\",
    i.RDB\$INDEX_TYPE AS \"indoption\",
    0 AS \"indispartial\"
FROM RDB\$INDICES i
LEFT JOIN RDB\$INDEX_SEGMENTS s ON i.RDB\$INDEX_NAME = s.RDB\$INDEX_NAME
LEFT JOIN RDB\$RELATION_CONSTRAINTS rc ON i.RDB\$INDEX_NAME = rc.RDB\$INDEX_NAME
WHERE i.RDB\$RELATION_NAME = " . q($table) . "
ORDER BY \"indisprimary\" DESC, \"indisunique\" DESC, s.RDB\$FIELD_POSITION") as $row) {
			$name = trim($row["relname"]);
			if (!isset($return[$name])) {
				$return[$name]["type"] = ($row["indisunique"] ? "UNIQUE" : "INDEX");
				$return[$name]["columns"] = [];
				$return[$name]["descs"] = [];
				$return[$name]["lengths"] = [];
			}
			$return[$name]["columns"][] = trim($row["column_name"]);
		}
		return $return;
	}

	function foreign_keys($table)
	{
		$return = [];
		foreach (get_rows("SELECT rc.rdb\$constraint_name as conname,
			rc.rdb\$update_rule, rc.rdb\$delete_rule,
			se.rdb\$field_name as source,
			rtc.rdb\$relation_name as target_table,
			te.rdb\$field_name as target
			FROM rdb\$relation_constraints rc
			JOIN rdb\$ref_constraints ref ON rc.rdb\$constraint_name = ref.rdb\$constraint_name
			JOIN rdb\$relation_constraints rtc ON ref.rdb\$const_name_uq = rtc.rdb\$constraint_name
			JOIN rdb\$index_segments se ON rc.rdb\$index_name = se.rdb\$index_name
			JOIN rdb\$index_segments te ON rtc.rdb\$index_name = te.rdb\$index_name
			WHERE rc.rdb\$relation_name = " . q($table) . "
			AND rc.rdb\$constraint_type = 'FOREIGN KEY'
		") as $row) {
			$row = array_map("trim", $row);
			$return[$row['conname']] = [
				"source" => [$row['source']],
				"ns" => "",
				"table" => $row['target_table'],
				"target" => [$row['target']],
				"on_delete" => $row['rdb$delete_rule'],
				"on_update" => $row['rdb$update_rule'],
				"definition" => "FOREIGN KEY (" . idf_escape($row['source']) . ") REFERENCES " . idf_escape($row['target_table']) . " (" . idf_escape($row['target']) . ")",
			];
		}
		return $return;
	}

	function backward_keys(string $table): array
	{
		return [];
	}

	function view($name)
	{
		$sql = "SELECT rdb\$view_source FROM rdb\$relations WHERE rdb\$relation_name = " . q($name);
		return ["select" => trim(Connection::get()->getValue($sql))];
	}

	function collations()
	{
		$result = [];
		foreach (get_rows("SELECT rdb\$collation_name FROM rdb\$collations") as $row) {
			$result[] = trim($row["rdb\$collation_name"]);
		}
		return $result;
	}

	function information_schema($db)
	{
		return false;
	}

	function error()
	{
		$return = h(Connection::get()->getError());
		return nl2br($return);
	}

	function create_database($db, $collation)
	{
		return queries("CREATE DATABASE " . idf_escape($db));
	}

	function drop_databases($databases)
	{
		Connection::get()->close();
		return true;
	}

	function rename_database($name, $collation)
	{
		return false;
	}

	function auto_increment()
	{
		return "";
	}

	function alter_table($table, $name, $fields, $foreign, $comment, $engine, $collation, $auto_increment, $partitioning)
	{
		$queries = [];
		if ($table != "" && $table != $name) {
			$queries[] = "ALTER TABLE " . table($table) . " RENAME TO " . table($name);
		}
		foreach ($fields as $field) {
			$column = idf_escape($field[0]);
			$val = $field[1];
			if (!$val) {
				$queries[] = "ALTER TABLE " . table($name) . " DROP $column";
			} else {
				if ($field[0] == "") {
					$queries[] = "ALTER TABLE " . table($name) . " ADD " . implode($val);
				} else {
					if ($column != $val[0]) {
						$queries[] = "ALTER TABLE " . table($name) . " ALTER $column TO $val[0]";
					}
					$queries[] = "ALTER TABLE " . table($name) . " ALTER COLUMN $val[0] TYPE $val[1]";
				}
			}
		}
		$queries = array_merge($queries, $foreign);

		if ($comment !== null) {
			$queries[] = "COMMENT ON TABLE " . table($name) . " IS " . q($comment);
		}
		foreach ($queries as $query) {
			if (!queries($query)) {
				return false;
			}
		}
		return true;
	}

	function alter_indexes($table, $alter)
	{
		$queries = [];
		foreach ($alter as $val) {
			if ($val[0] != "INDEX") {
				$queries[] = ($val[2] == "DROP"
					? "ALTER TABLE " . table($table) . " DROP CONSTRAINT " . idf_escape($val[1])
					: "ALTER TABLE " . table($table) . " ADD CONSTRAINT " . idf_escape($val[1]) . " $val[0] (" . implode(", ", $val[2]) . ")"
				);
			} elseif ($val[2] == "DROP") {
				$queries[] = "DROP INDEX " . idf_escape($val[1]);
			} else {
				$queries[] = "CREATE INDEX " . idf_escape($val[1] != "" ? $val[1] : uniqid($table . "_")) . " ON " . table($table) . " (" . implode(", ", $val[2]) . ")";
			}
		}
		foreach ($queries as $query) {
			if (!queries($query)) {
				return false;
			}
		}
		return true;
	}

	function truncate_tables($tables)
	{
		foreach ($tables as $table) {
			if (!queries("DELETE FROM " . table($table))) {
				return false;
			}
		}
		return true;
	}

	function drop_views($views)
	{
		return drop_tables($views);
	}

	function drop_tables($tables)
	{
		foreach ($tables as $table) {
			$status = table_status($table);
			if (!queries("DROP " . strtoupper($status["Engine"]) . " " . table($table))) {
				return false;
			}
		}
		return true;
	}

	function move_tables($tables, $views, $target)
	{
		return false;
	}

	function trigger($name, $table)
	{
		$return = [];
		foreach (get_rows("SELECT rdb\$trigger_name AS name, 
			rdb\$trigger_type, 
			rdb\$trigger_source,
			rdb\$trigger_inactive
			FROM rdb\$triggers
			WHERE rdb\$relation_name = " . q($table) . "
				AND rdb\$trigger_name = " . q($name)
		) as $row) {
			$return = [
				"Trigger" => trim($row["name"]),
				"Timing" => "",
				"Event" => "",
				"Type" => "FOR EACH ROW",
				"Statement" => trim($row["rdb\$trigger_source"])
			];
		}
		return $return;
	}

	function triggers($table)
	{
		$return = [];
		foreach (get_rows("SELECT rdb\$trigger_name FROM rdb\$triggers WHERE rdb\$relation_name = " . q($table)) as $row) {
			$trigger = trigger(trim($row["rdb\$trigger_name"]), $table);
			$return[$trigger["Trigger"]] = [$trigger["Timing"], $trigger["Event"]];
		}
		return $return;
	}

	function trigger_options()
	{
		return [
			"Timing" => ["BEFORE", "AFTER"],
			"Event" => ["INSERT", "UPDATE", "DELETE"],
			"Type" => ["FOR EACH ROW"],
		];
	}

	function routine($name, $type)
	{
		$info = first(get_rows('SELECT rdb$procedure_source as routine_definition
			FROM rdb$procedures
			WHERE rdb$procedure_name = ' . q($name)));
		return [
			"fields" => [],
			"returns" => [],
			"definition" => trim($info["routine_definition"]),
			"language" => "sql",
			"comment" => null,
		];
	}

	function routines()
	{
		return get_rows('SELECT rdb$procedure_name AS "SPECIFIC_NAME", rdb$procedure_name AS "ROUTINE_NAME", \'PROCEDURE\' AS "ROUTINE_TYPE", null AS "DTD_IDENTIFIER", null AS ROUTINE_COMMENT
			FROM rdb$procedures
			ORDER BY rdb$procedure_name');
	}

	function routine_languages()
	{
		return ["sql"];
	}

	function routine_id($name, $row)
	{
		return idf_escape($name);
	}

	function last_id($result)
	{
		return 0;
	}

	function explain(Connection $connection, string $query)
	{
		return null;
	}

	function found_rows($table_status, $where)
	{
		return false;
	}

	function types()
	{
		return [];
	}

	function type_values($id)
	{
		return "";
	}

	function schemas(): array
	{
		return [];
	}

	function get_schema(): string
	{
		return "";
	}

	function set_schema(string $schema, ?Connection $connection = null): bool
	{
		return false;
	}

	function foreign_keys_sql($table)
	{
		$return = "";
		$status = table_status($table);
		$fkeys = foreign_keys($table);
		ksort($fkeys);

		foreach ($fkeys as $fkey_name => $fkey) {
			$return .= "ALTER TABLE " . idf_escape($status['Name']) . " ADD CONSTRAINT " . idf_escape($fkey_name) . " $fkey[definition];\n";
		}

		return ($return ? "$return\n" : $return);
	}

	function create_sql($table, $auto_increment, $style)
	{
		$return_parts = [];
		$status = table_status($table);
		if (is_view($status)) {
			$view = view($table);
			return rtrim("CREATE VIEW " . idf_escape($table) . " AS $view[select]", ";");
		}
		$fields = fields($table);
		if (!$status || empty($fields)) {
			return false;
		}
		$return = "CREATE TABLE " . idf_escape($status['Name']) . " (\n    ";
		foreach ($fields as $field) {
			$part = idf_escape($field['field']) . ' ' . ($field['full_type'] ?? "UNKNOWN");
			if ($field['default']) {
				$part .= " DEFAULT " . $field['default'];
			}
			if (!$field['null']) {
				$part .= " NOT NULL";
			}
			$return_parts[] = $part;
		}
		foreach (indexes($table) as $index_name => $index) {
			if ($index['type'] == 'PRIMARY' || $index['type'] == 'UNIQUE') {
				$return_parts[] = "CONSTRAINT " . idf_escape($index_name) . " " . $index['type'] . " (" . implode(', ', array_map('AdminNeo\idf_escape', $index['columns'])) . ")";
			}
		}
		$return .= implode(",\n    ", $return_parts) . "\n);";
		return rtrim($return, ';');
	}

	function truncate_sql($table)
	{
		return "DELETE FROM " . table($table);
	}

	function trigger_sql($table)
	{
		$status = table_status($table);
		$return = "";
		foreach (triggers($table) as $trg_id => $trg) {
			$trigger = trigger($trg_id, $status['Name']);
			$return .= "\nCREATE TRIGGER " . idf_escape($trigger['Trigger']) . " $trigger[Timing] $trigger[Event] FOR " . idf_escape($status['Name']) . " $trigger[Type] AS $trigger[Statement];\n";
		}
		return $return;
	}

	function use_sql($database)
	{
		return '-- connect to database externally: ' . idf_escape($database);
	}

	function show_variables()
	{
		return [];
	}

	function process_list()
	{
		return [];
	}

	function convert_field($field)
	{
	}

	function unconvert_field(array $field, $return)
	{
		return $return;
	}

	function support($feature)
	{
		$supported = [
			"check",
			"database",
			"table",
			"columns",
			"sql",
			"indexes",
			"comment",
			"view",
			"routine",
			"sequence",
			"trigger",
			"type",
			"variables",
			"drop_col",
			"dump"
		];
		return in_array($feature, $supported, true);
	}

	function kill_process($val)
	{
		return false;
	}

	function connection_id()
	{
		return null;
	}

	function max_connections()
	{
		return null;
	}
}