<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found.\n");
}

mysqli_report(MYSQLI_REPORT_OFF);

function complaint_migration_rows(mysqli $db, string $sql): array
{
    $result = $db->query($sql);
    if (!$result) {
        throw new RuntimeException('A schema preflight query failed.');
    }
    $rows = $result->fetch_all(MYSQLI_ASSOC);
    $result->free();
    return $rows;
}

function complaint_migration_has_sql_code(string $part): bool
{
    $quote = null;
    $lineComment = false;
    $blockComment = false;
    $length = strlen($part);

    for ($i = 0; $i < $length; $i++) {
        $char = $part[$i];
        $next = $i + 1 < $length ? $part[$i + 1] : '';

        if ($lineComment) {
            if ($char === "\n" || $char === "\r") $lineComment = false;
            continue;
        }
        if ($blockComment) {
            if ($char === '*' && $next === '/') {
                $blockComment = false;
                $i++;
            }
            continue;
        }
        if ($quote !== null) {
            return true;
        }
        if ($char === "'" || $char === '"' || $char === '`') return true;
        if ($char === '#' || ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($part[$i + 2])))) {
            $lineComment = true;
            if ($char === '-') $i++;
            continue;
        }
        if ($char === '/' && $next === '*') {
            $third = $part[$i + 2] ?? '';
            // MySQL/MariaDB executable comments can contain active SQL.
            if ($third === '!' || $third === 'M') return true;
            $blockComment = true;
            $i++;
            continue;
        }
        if (!ctype_space($char)) return true;
    }

    return false;
}

function complaint_migration_first_keyword(string $statement): ?string
{
    $quote = null;
    $lineComment = false;
    $blockComment = false;
    $length = strlen($statement);

    for ($i = 0; $i < $length;) {
        $char = $statement[$i];
        $next = $i + 1 < $length ? $statement[$i + 1] : '';
        if ($lineComment) {
            if ($char === "\n" || $char === "\r") $lineComment = false;
            $i++;
            continue;
        }
        if ($blockComment) {
            if ($char === '*' && $next === '/') { $blockComment = false; $i += 2; }
            else $i++;
            continue;
        }
        if ($quote !== null) return null;
        if ($char === "'" || $char === '"' || $char === '`') return null;
        if ($char === '#' || ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($statement[$i + 2])))) {
            $lineComment = true;
            $i += $char === '#' ? 1 : 2;
            continue;
        }
        if ($char === '/' && $next === '*') {
            $third = $statement[$i + 2] ?? '';
            if ($third === '!' || $third === 'M') return null;
            $blockComment = true;
            $i += 2;
            continue;
        }
        if (ctype_alpha($char) || $char === '_') {
            $start = $i;
            while ($i < $length && (ctype_alnum($statement[$i]) || $statement[$i] === '_')) $i++;
            return strtoupper(substr($statement, $start, $i - $start));
        }
        if (!ctype_space($char)) return null;
        $i++;
    }
    return null;
}

function complaint_migration_split(string $sql, ?string &$parseError = null): array
{
    $parts = [];
    $buffer = '';
    $quote = null;
    $lineComment = false;
    $blockComment = false;
    $length = strlen($sql);

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';
        $buffer .= $char;

        if ($lineComment) {
            if ($char === "\n" || $char === "\r") $lineComment = false;
            continue;
        }
        if ($blockComment) {
            if ($char === '*' && $next === '/') {
                $buffer .= '/';
                $i++;
                $blockComment = false;
            }
            continue;
        }
        if ($quote !== null) {
            if ($char === '\\' && $i + 1 < $length) {
                $buffer .= $sql[++$i];
                continue;
            }
            if ($char === $quote) {
                if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                    $buffer .= $sql[++$i];
                    continue;
                }
                $quote = null;
            }
            continue;
        }
        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
            continue;
        }
        if ($char === '#' || ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2])))) {
            $lineComment = true;
            if ($char === '-') $buffer .= $sql[++$i];
            continue;
        }
        if ($char === '/' && $next === '*') {
            $buffer .= '*';
            $i++;
            $blockComment = true;
            continue;
        }
        if ($char === ';') {
            $part = trim($buffer);
            if ($part !== '' && complaint_migration_has_sql_code($part)) $parts[] = $part;
            $buffer = '';
        }
    }
    if ($quote !== null) $parseError = 'Unterminated quoted value in migration SQL.';
    if ($blockComment) $parseError = 'Unterminated block comment in migration SQL.';
    $tail = trim($buffer);
    if ($tail !== '' && complaint_migration_has_sql_code($tail)) $parts[] = $tail;
    return $parts;
}

function complaint_migration_has_use(string $sql): bool
{
    $length = strlen($sql);
    $quote = null;
    $lineComment = false;
    $blockComment = false;
    for ($i = 0; $i < $length;) {
        $char = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';
        if ($lineComment) {
            if ($char === "\n" || $char === "\r") $lineComment = false;
            $i++;
            continue;
        }
        if ($blockComment) {
            if ($char === '*' && $next === '/') { $blockComment = false; $i += 2; }
            else $i++;
            continue;
        }
        if ($quote !== null) {
            if ($char === '\\') { $i += 2; continue; }
            if ($char === $quote) {
                if ($i + 1 < $length && $sql[$i + 1] === $quote) { $i += 2; continue; }
                $quote = null;
            }
            $i++;
            continue;
        }
        if ($char === "'" || $char === '"' || $char === '`') { $quote = $char; $i++; continue; }
        if ($char === '#' || ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2])))) {
            $lineComment = true; $i += $char === '#' ? 1 : 2; continue;
        }
        if ($char === '/' && $next === '*') {
            $third = $sql[$i + 2] ?? '';
            if ($third === '!' || $third === 'M') return true;
            $blockComment = true; $i += 2; continue;
        }
        if (ctype_alpha($char) || $char === '_') {
            $start = $i;
            while ($i < $length && (ctype_alnum($sql[$i]) || $sql[$i] === '_')) $i++;
            if (strtoupper(substr($sql, $start, $i - $start)) === 'USE') return true;
            continue;
        }
        $i++;
    }
    return false;
}

function complaint_migration_column_rows(mysqli $db, string $table): array
{
    $table = $db->real_escape_string($table);
    return complaint_migration_rows($db,
        "SELECT column_name,data_type,column_type,is_nullable,column_default,character_maximum_length,
                datetime_precision,collation_name,extra
         FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='{$table}' ORDER BY ordinal_position");
}

function complaint_migration_normalize_type(string $type): string
{
    $type = trim($type);
    if (preg_match('/^(enum|set)\s*\((.*)\)$/is', $type, $matches)) {
        $kind = strtolower($matches[1]);
        $body = $matches[2];
        $labels = [];
        $length = strlen($body);
        $offset = 0;
        while ($offset < $length) {
            while ($offset < $length && ctype_space($body[$offset])) $offset++;
            if ($offset >= $length || $body[$offset] !== "'") return 'invalid-enum:' . $type;
            $offset++;
            $label = '';
            $closed = false;
            while ($offset < $length) {
                $char = $body[$offset++];
                if ($char === "\\" && $offset < $length) {
                    $label .= $body[$offset++];
                } elseif ($char === "'") {
                    if ($offset < $length && $body[$offset] === "'") {
                        $label .= "'";
                        $offset++;
                    } else {
                        $closed = true;
                        break;
                    }
                } else {
                    $label .= $char;
                }
            }
            if (!$closed) return 'invalid-enum:' . $type;
            $labels[] = $label;
            while ($offset < $length && ctype_space($body[$offset])) $offset++;
            if ($offset === $length) break;
            if ($body[$offset] !== ',') return 'invalid-enum:' . $type;
            $offset++;
        }
        return $kind . ':' . json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    $type = strtolower((string)preg_replace('/\s+/', ' ', $type));
    // MariaDB may display integer widths even though they do not change the integer type.
    $type = preg_replace('/^(tinyint|smallint|mediumint|int|integer|bigint)\(\d+\)( unsigned| zerofill)?$/', '$1$2', $type);
    return $type;
}

function complaint_migration_default_value($raw): array
{
    if ($raw === null) return ['kind' => 'absent', 'value' => null];
    $value = trim((string)$raw);
    if (strcasecmp($value, 'NULL') === 0) return ['kind' => 'sql_null', 'value' => null];
    if (preg_match('/^current_timestamp(?:\(\))?$/i', $value)) {
        return ['kind' => 'expression', 'value' => 'current_timestamp()'];
    }
    if (strlen($value) >= 2 && $value[0] === "'" && substr($value, -1) === "'") {
        $literal = substr($value, 1, -1);
        $literal = str_replace(["''", "\\'", "\\\\"], ["'", "'", "\\"], $literal);
        return ['kind' => 'literal', 'value' => $literal];
    }
    return ['kind' => 'literal', 'value' => $value];
}

function complaint_migration_normalize_number(string $value): ?string
{
    $value = trim($value);
    if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $value, $matches)
        || (($matches[2] ?? '') === '' && ($matches[3] ?? '') === '')) return null;
    $sign = ($matches[1] ?? '') === '-' ? '-' : '';
    $integer = ltrim($matches[2] ?? '', '0');
    $fraction = rtrim($matches[3] ?? '', '0');
    if ($integer === '') $integer = '0';
    if ($integer === '0' && $fraction === '') $sign = '';
    return $sign . $integer . ($fraction === '' ? '' : '.' . $fraction);
}

function complaint_migration_default_matches(array $column, $expectedDefault): bool
{
    $actual = complaint_migration_default_value($column['column_default'] ?? null);
    if ($expectedDefault === '__no_default__') return $actual['kind'] === 'absent';
    if ($expectedDefault === '__sql_null__') return $actual['kind'] === 'sql_null';
    if ($expectedDefault === '__current_timestamp__') {
        return $actual['kind'] === 'expression' && $actual['value'] === 'current_timestamp()';
    }
    if ($expectedDefault === '__implicit_first_enum__') {
        if ($actual['kind'] === 'absent') return true;
        if (!preg_match('/^enum\s*\(\s*\'((?:\\\\.|[^\'\\\\])*)\'/is', (string)$column['column_type'], $first)) return false;
        $firstValue = stripcslashes(str_replace("''", "'", $first[1]));
        return $actual['kind'] === 'literal' && $actual['value'] === $firstValue;
    }
    if ($actual['kind'] !== 'literal') return false;
    $dataType = strtolower((string)($column['data_type'] ?? ''));
    if (in_array($dataType, ['tinyint','smallint','mediumint','int','integer','bigint','decimal','numeric','float','double','real'], true)) {
        $actualNumber = complaint_migration_normalize_number((string)$actual['value']);
        $expectedNumber = complaint_migration_normalize_number((string)$expectedDefault);
        return $actualNumber !== null && $expectedNumber !== null && $actualNumber === $expectedNumber;
    }
    return $actual['value'] === (string)$expectedDefault;
}

function complaint_migration_show_value($value): string
{
    if ($value === '__no_default__') return '(no explicit default)';
    if ($value === '__sql_null__') return 'SQL NULL';
    if ($value === '__current_timestamp__') return 'CURRENT_TIMESTAMP';
    if ($value === '__implicit_first_enum__') return '(implicit first enum value)';
    return var_export($value, true);
}

function complaint_migration_check_column(array $columns, string $table, string $name, array $allowedTypes,
    string $nullable, $expectedDefault, array &$issues, bool $required = false,
    ?int $expectedLength = null, ?string $expectedExtra = null, ?int $expectedPrecision = null): void
{
    if (!isset($columns[$name])) {
        if ($required) $issues[] = "Missing required column {$table}.{$name}.";
        return;
    }
    $column = $columns[$name];
    $type = complaint_migration_normalize_type((string)$column['column_type']);
    $normalizedAllowedTypes = array_map('complaint_migration_normalize_type', $allowedTypes);
    if (!in_array($type, $normalizedAllowedTypes, true)) {
        $issues[] = "Column {$table}.{$name} type mismatch: expected [" . implode(' | ', $allowedTypes)
            . "], observed " . (string)$column['column_type'] . '.';
    }
    if (strtoupper((string)$column['is_nullable']) !== $nullable) {
        $issues[] = "Column {$table}.{$name} nullability mismatch: expected {$nullable}, observed " . (string)$column['is_nullable'] . '.';
    }
    if ($expectedLength !== null && (int)$column['character_maximum_length'] !== $expectedLength) {
        $issues[] = "Column {$table}.{$name} length mismatch: expected {$expectedLength}, observed " . var_export($column['character_maximum_length'], true) . '.';
    }
    if ($expectedPrecision !== null && (int)$column['datetime_precision'] !== $expectedPrecision) {
        $issues[] = "Column {$table}.{$name} datetime precision mismatch: expected {$expectedPrecision}, observed " . var_export($column['datetime_precision'], true) . '.';
    }
    if ($expectedExtra !== null && strtolower((string)$column['extra']) !== strtolower($expectedExtra)) {
        $issues[] = "Column {$table}.{$name} attributes mismatch: expected {$expectedExtra}, observed " . (string)$column['extra'] . '.';
    }
    if ($expectedDefault !== '__any__' && !complaint_migration_default_matches($column, $expectedDefault)) {
        $issues[] = "Column {$table}.{$name} default mismatch: expected " . complaint_migration_show_value($expectedDefault)
            . ', observed ' . complaint_migration_show_value($column['column_default'] ?? null) . '.';
    }
}

function complaint_migration_index_rows(mysqli $db, string $table, string $index): array
{
    $table = $db->real_escape_string($table);
    $index = $db->real_escape_string($index);
    return complaint_migration_rows($db,
        "SELECT column_name,non_unique,seq_in_index,sub_part,collation,index_type,packed,comment,index_comment,nullable
         FROM information_schema.statistics
         WHERE table_schema=DATABASE() AND table_name='{$table}' AND index_name='{$index}' ORDER BY seq_in_index");
}

function complaint_migration_check_index(mysqli $db, string $table, string $index, array $columns,
    bool $unique, array &$issues, bool $required): void
{
    $rows = complaint_migration_index_rows($db, $table, $index);
    if (!$rows) {
        if ($required) $issues[] = "Required index {$table}.{$index} is missing.";
        return;
    }
    $observedColumns = array_column($rows, 'column_name');
    if ($observedColumns !== $columns) {
        $issues[] = "Index {$table}.{$index} ordered columns mismatch: expected [" . implode(',', $columns)
            . "], observed [" . implode(',', array_map(static fn($value) => (string)$value, $observedColumns)) . '].';
    }
    $observedUnique = (int)$rows[0]['non_unique'] === 0;
    if ($observedUnique !== $unique) {
        $issues[] = "Index {$table}.{$index} uniqueness mismatch: expected " . ($unique ? 'UNIQUE' : 'NON-UNIQUE')
            . ', observed ' . ($observedUnique ? 'UNIQUE' : 'NON-UNIQUE') . '.';
    }
    foreach ($rows as $offset => $row) {
        $position = $offset + 1;
        if ($row['sub_part'] !== null) {
            $issues[] = "Index {$table}.{$index} column {$position} prefix mismatch: expected full column (NULL), observed "
                . var_export($row['sub_part'], true) . '.';
        }
        if (strtoupper((string)$row['index_type']) !== 'BTREE') {
            $issues[] = "Index {$table}.{$index} type mismatch: expected BTREE, observed " . (string)$row['index_type'] . '.';
        }
        if (strtoupper((string)$row['collation']) !== 'A') {
            $issues[] = "Index {$table}.{$index} sort direction mismatch at column {$position}: expected ASC (A), observed "
                . var_export($row['collation'], true) . '.';
        }
        if ($row['packed'] !== null) {
            $issues[] = "Index {$table}.{$index} packed attribute mismatch at column {$position}: expected NULL, observed "
                . var_export($row['packed'], true) . '.';
        }
        foreach (['comment', 'index_comment'] as $commentField) {
            if ((string)$row[$commentField] !== '') {
                $issues[] = "Index {$table}.{$index} {$commentField} mismatch: expected empty, observed "
                    . var_export($row[$commentField], true) . '.';
            }
        }
        $columnName = $db->real_escape_string((string)$row['column_name']);
        $columnRows = complaint_migration_rows($db,
            "SELECT is_nullable FROM information_schema.columns
             WHERE table_schema=DATABASE() AND table_name='{$table}' AND column_name='{$columnName}'");
        $expectedNullable = $columnRows
            ? (strtoupper((string)$columnRows[0]['is_nullable']) === 'YES' ? 'YES' : '')
            : '(column missing)';
        if (!$columnRows || strtoupper((string)$row['nullable']) !== strtoupper($expectedNullable)) {
            $issues[] = "Index {$table}.{$index} nullable attribute mismatch at column {$position}: expected "
                . ($expectedNullable === '' ? '(blank/non-nullable)' : $expectedNullable) . ', observed ' . (string)$row['nullable'] . '.';
        }
    }
}

function complaint_migration_fk_rows(mysqli $db, string $table, string $column): array
{
    $table = $db->real_escape_string($table);
    $column = $db->real_escape_string($column);
    return complaint_migration_rows($db,
        "SELECT k.constraint_name,k.column_name,k.referenced_table_schema,k.referenced_table_name,k.referenced_column_name,
                r.delete_rule,r.update_rule
         FROM information_schema.key_column_usage k
         LEFT JOIN information_schema.referential_constraints r
           ON r.constraint_schema=k.constraint_schema AND r.constraint_name=k.constraint_name
         WHERE k.constraint_schema=DATABASE() AND k.table_name='{$table}' AND k.column_name='{$column}'
           AND k.referenced_table_name IS NOT NULL");
}

function complaint_migration_check_schema(mysqli $db): array
{
    $issues = [];
    $databaseRows = complaint_migration_rows($db, 'SELECT DATABASE() AS database_name');
    $currentSchema = (string)($databaseRows[0]['database_name'] ?? '');
    if ($currentSchema === '') $issues[] = 'Could not determine the current schema for foreign-key validation.';
    $requiredColumns = [
        'hostel_complaints' => ['id','student_id','student_name','room_no','category','subject','description','status','admin_response','updated_by','created_at','updated_at'],
        'hostel_complaint_updates' => ['id','complaint_id','status','response','admin_id','changed_at'],
        'student_notifications' => ['id','recipient_role','student_id','notification_type','complaint_update_id','complaint_id','read_at'],
    ];
    $columns = [];
    foreach ($requiredColumns as $table => $names) {
        $columns[$table] = [];
        foreach (complaint_migration_column_rows($db, $table) as $column) $columns[$table][$column['column_name']] = $column;
        foreach ($names as $name) if (!isset($columns[$table][$name])) $issues[] = "Missing baseline column {$table}.{$name}.";
    }

    $baselineDefinitions = [
        'hostel_complaints' => [
            'id' => [['int(11)'],'NO','__no_default__',null,'auto_increment'],
            'student_id' => [['int(11)'],'NO','__no_default__'],
            'student_name' => [['varchar(511)'],'NO','__no_default__',511],
            'room_no' => [['int(11)'],'YES','__sql_null__'],
            'category' => [["enum('Maintenance','Cleanliness','Food','Facilities','Staff','Safety','Other')"],'NO','__no_default__'],
            'subject' => [['varchar(200)'],'NO','__no_default__',200],
            'description' => [['text'],'NO','__no_default__'],
            'status' => [["enum('Open','In Progress','Resolved','Closed')"],'NO','Open'],
            'admin_response' => [['text'],'YES','__sql_null__'],
            'updated_by' => [['int(11)'],'YES','__sql_null__'],
            'created_at' => [['datetime'],'NO','__current_timestamp__',null,null,0],
            'updated_at' => [['datetime'],'NO','__current_timestamp__',null,'on update current_timestamp()',0],
        ],
        'hostel_complaint_updates' => [
            'id' => [['int(11)'],'NO','__no_default__',null,'auto_increment'],
            'complaint_id' => [['int(11)'],'NO','__no_default__'],
            'status' => [["enum('Open','In Progress','Resolved','Closed')"],'NO','__no_default__'],
            'response' => [['text'],'YES','__sql_null__'],
            'admin_id' => [['int(11)'],'YES','__sql_null__'],
            'changed_at' => [['datetime'],'NO','__current_timestamp__',null,null,0],
        ],
        'student_notifications' => [
            'id' => [['int(11)'],'NO','__no_default__',null,'auto_increment'],
            'student_id' => [['int(11)'],'YES','__sql_null__'],
            'leave_application_id' => [['int(11)'],'YES','__sql_null__'],
            'complaint_update_id' => [['int(11)'],'YES','__sql_null__'],
            'fine_id' => [['int(11)'],'YES','__sql_null__'],
            'complaint_id' => [['int(11)'],'YES','__sql_null__'],
            'created_at' => [['datetime'],'NO','__current_timestamp__',null,null,0],
            'read_at' => [['datetime'],'YES','__sql_null__',null,null,0],
        ],
    ];
    foreach ($baselineDefinitions as $table => $definitions) {
        foreach ($definitions as $name => $definition) {
            [$types,$nullable,$default,$length,$extra,$precision] = array_pad($definition,6,null);
            complaint_migration_check_column($columns[$table] ?? [],$table,$name,$types,$nullable,$default,$issues,true,$length,$extra,$precision);
        }
    }
    foreach (['hostel_complaints','hostel_complaint_updates','student_notifications'] as $table) {
        $engineRows = complaint_migration_rows($db,
            "SELECT engine FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='" . $db->real_escape_string($table) . "'");
        if ($engineRows && strtoupper((string)$engineRows[0]['engine']) !== 'INNODB') {
            $issues[] = "Table {$table} must use InnoDB for transactional workflow changes.";
        }
    }

    // New columns may be absent before migration. If present, they must already match exactly.
    $newColumnDefinitions = [
        'hostel_complaints' => [
            'assigned_role' => [["enum('admin','chief_warden','principal')"], 'NO', 'admin'],
            'response_due_at' => [['datetime'], 'YES', '__sql_null__',0],
            'resolved_at' => [['datetime'], 'YES', '__sql_null__',0],
            'resolution_audit_id' => [['int'], 'YES', '__sql_null__'],
        ],
        'hostel_complaint_updates' => [
            'actor_role' => [["enum('student','admin','chief_warden','principal')"], 'YES', '__sql_null__'],
            'actor_id' => [['int'], 'YES', '__sql_null__'],
            'action' => [["enum('submission','response','status_change','escalation','resolved','reopened')"], 'YES', '__sql_null__'],
            'source_role' => [["enum('admin','chief_warden','principal')"], 'YES', '__sql_null__'],
            'destination_role' => [["enum('admin','chief_warden','principal')"], 'YES', '__sql_null__'],
            'explanation' => [['text'], 'YES', '__sql_null__'],
        ],
        'student_notifications' => ['staff_id' => [['int'], 'YES', '__sql_null__']],
    ];
    foreach ($newColumnDefinitions as $table => $definitions) {
        foreach ($definitions as $name => $definition) {
            [$types,$nullable,$default,$precision] = array_pad($definition,4,null);
            complaint_migration_check_column($columns[$table] ?? [], $table, $name, $types, $nullable, $default, $issues,false,null,null,$precision);
        }
    }

    // Enum changes are allowed only from the captured original definitions or the exact migrated definitions.
    $notificationEnums = [
        'recipient_role' => ["enum('student','admin')", "enum('student','admin','chief_warden','principal')"],
        'notification_type' => [
            "enum('leave_decision','complaint_update','fine_update','admin_fine','admin_leave_application','admin_complaint')",
            "enum('leave_decision','complaint_update','fine_update','admin_fine','admin_leave_application','admin_complaint','complaint_escalation')",
        ],
    ];
    foreach ($notificationEnums as $name => $allowedTypes) {
        if (!isset($columns['student_notifications'][$name])) continue;
        $column = $columns['student_notifications'][$name];
        $normalizedAllowedTypes = array_map('complaint_migration_normalize_type', $allowedTypes);
        if (!in_array(complaint_migration_normalize_type((string)$column['column_type']), $normalizedAllowedTypes, true)) {
            $issues[] = "student_notifications.{$name} enum mismatch: expected [" . implode(' | ', $allowedTypes)
                . "], observed " . (string)$column['column_type'] . '; migration refused.';
        }
        $nullable = $name === 'recipient_role' ? 'NO' : 'NO';
        if (strtoupper((string)$column['is_nullable']) !== $nullable) $issues[] = "student_notifications.{$name} has incompatible nullability.";
        if ($name === 'recipient_role' && !complaint_migration_default_matches($column, 'student')) {
            $issues[] = "student_notifications.recipient_role default mismatch: expected 'student', observed "
                . complaint_migration_show_value($column['column_default'] ?? null) . '.';
        }
        if ($name === 'notification_type' && !complaint_migration_default_matches($column, '__no_default__')) {
            $issues[] = 'student_notifications.notification_type default mismatch: expected no explicit default, observed '
                . complaint_migration_show_value($column['column_default'] ?? null) . '.';
        }
        $tableCollationRows = complaint_migration_rows($db,
            "SELECT table_collation FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='student_notifications'");
        if ($tableCollationRows && $column['collation_name'] !== $tableCollationRows[0]['table_collation']) {
            $issues[] = "student_notifications.{$name} has a non-default collation which the migration would not preserve.";
        }
    }

    // Verify the existing keys and notification relationship used by the application.
    foreach ([['hostel_complaints','PRIMARY',['id']],['hostel_complaint_updates','PRIMARY',['id']],['student_notifications','PRIMARY',['id']]] as [$table,$index,$indexColumns]) {
        complaint_migration_check_index($db,$table,$index,$indexColumns,true,$issues,true);
    }
    $preservedIndexes = [
        ['hostel_complaints','idx_complaints_student_date',['student_id','created_at'],false],
        ['hostel_complaints','idx_complaints_status_category',['status','category'],false],
        ['hostel_complaints','idx_complaints_room',['room_no'],false],
        ['hostel_complaints','fk_complaints_updated_by',['updated_by'],false],
        ['hostel_complaint_updates','idx_complaint_updates_history',['complaint_id','changed_at'],false],
        ['hostel_complaint_updates','fk_complaint_updates_admin',['admin_id'],false],
        ['student_notifications','uq_student_notification_leave',['notification_type','leave_application_id'],true],
        ['student_notifications','uq_student_notification_complaint',['notification_type','complaint_update_id'],true],
        ['student_notifications','idx_student_notifications_unread',['student_id','notification_type','read_at'],false],
        ['student_notifications','fk_student_notifications_leave',['leave_application_id'],false],
        ['student_notifications','fk_student_notifications_complaint_update',['complaint_update_id'],false],
        ['student_notifications','idx_notification_admin_unread',['recipient_role','notification_type','read_at'],false],
        ['student_notifications','idx_notification_fine_seen',['student_id','fine_id','read_at'],false],
        ['student_notifications','idx_notification_complaint_seen',['recipient_role','complaint_id','read_at'],false],
        ['student_notifications','fk_notification_fine',['fine_id'],false],
        ['student_notifications','fk_notification_complaint',['complaint_id'],false],
    ];
    foreach ($preservedIndexes as [$table,$name,$indexColumns,$unique]) {
        complaint_migration_check_index($db,$table,$name,$indexColumns,$unique,$issues,true);
    }
    $notificationUnique = complaint_migration_rows($db,
        "SELECT index_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='student_notifications' GROUP BY index_name HAVING GROUP_CONCAT(column_name ORDER BY seq_in_index SEPARATOR ',')='notification_type,complaint_update_id' AND MIN(non_unique)=0");
    if (!$notificationUnique) $issues[] = 'The existing unique notification_type/complaint_update_id index is missing or incompatible.';

    $existingForeignKeys = [
        ['hostel_complaints','student_id','userregistration','id',['RESTRICT','NO ACTION'],'CASCADE'],
        ['hostel_complaints','updated_by','admin','id',['SET NULL'],'CASCADE'],
        ['hostel_complaint_updates','complaint_id','hostel_complaints','id',['RESTRICT','NO ACTION'],['RESTRICT','NO ACTION']],
        ['hostel_complaint_updates','admin_id','admin','id',['SET NULL'],'CASCADE'],
        ['student_notifications','student_id','userregistration','id',['RESTRICT','NO ACTION'],'CASCADE'],
        ['student_notifications','leave_application_id','leave_applications','id',['CASCADE'],'CASCADE'],
        ['student_notifications','complaint_update_id','hostel_complaint_updates','id',['CASCADE'],'CASCADE'],
        ['student_notifications','fine_id','student_fines','id',['CASCADE'],'CASCADE'],
        ['student_notifications','complaint_id','hostel_complaints','id',['CASCADE'],'CASCADE'],
    ];
    foreach ($existingForeignKeys as [$table,$column,$targetTable,$targetColumn,$deleteRules,$updateRules]) {
        $rows = complaint_migration_fk_rows($db,$table,$column);
        $matching = array_values(array_filter($rows, static function ($row) use ($currentSchema,$targetTable,$targetColumn,$deleteRules,$updateRules) {
            return $row['referenced_table_schema'] === $currentSchema
                && $row['referenced_table_name'] === $targetTable && $row['referenced_column_name'] === $targetColumn
                && in_array(strtoupper((string)$row['delete_rule']), (array)$deleteRules, true)
                && in_array(strtoupper((string)$row['update_rule']), (array)$updateRules, true);
        }));
        if (count($matching) !== 1 || count($rows) !== 1) {
            $observed = array_map(static function ($row) {
                return $row['constraint_name'] . ': ' . $row['referenced_table_schema'] . '.' . $row['referenced_table_name']
                    . '.' . $row['referenced_column_name'] . ' ON DELETE ' . $row['delete_rule'] . ' ON UPDATE ' . $row['update_rule'];
            }, $rows);
            $issues[] = "Foreign key {$table}.{$column} mismatch: expected {$currentSchema}.{$targetTable}.{$targetColumn} ON DELETE "
                . implode('|', (array)$deleteRules) . ' ON UPDATE ' . implode('|', (array)$updateRules)
                . '; observed [' . implode('; ', $observed) . '].';
        }
    }

    $existingTables = [
        'hostel_complaint_settings' => [
            'id' => [['tinyint unsigned'], 'NO', '__no_default__'],
            'deadline_minutes' => [['smallint unsigned'], 'NO', '2'],
            'updated_at' => [['datetime'], 'NO', '__current_timestamp__',0],
        ],
        'hostel_complaint_staff' => [
            'id' => [['int(11)'], 'NO', '__no_default__'],
            'username' => [['varchar(100)'], 'NO', '__no_default__'],
            'password_hash' => [['varchar(255)'], 'NO', '__no_default__'],
            'role' => [["enum('chief_warden','principal')"], 'NO', '__no_default__'],
            'is_active' => [['tinyint'], 'NO', '1'],
            'created_at' => [['datetime'], 'NO', '__current_timestamp__',0],
            'updated_at' => [['datetime'], 'NO', '__current_timestamp__',0],
        ],
    ];
    foreach ($existingTables as $table => $definitions) {
        $exists = complaint_migration_rows($db,
            "SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='" . $db->real_escape_string($table) . "'");
        if (!$exists) continue;
        $tableColumns = [];
        foreach (complaint_migration_column_rows($db,$table) as $column) $tableColumns[$column['column_name']] = $column;
        if (array_keys($tableColumns) !== array_keys($definitions)) {
            $issues[] = "Existing table {$table} has an incompatible column set.";
            continue;
        }
        foreach ($definitions as $name => $definition) {
            [$types,$nullable,$default,$precision] = array_pad($definition,4,null);
            complaint_migration_check_column($tableColumns,$table,$name,$types,$nullable,$default,$issues,true,null,null,$precision);
        }
        $tableOptions = complaint_migration_rows($db,
            "SELECT engine,table_collation FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='" . $db->real_escape_string($table) . "'");
        if (!$tableOptions || strtoupper((string)$tableOptions[0]['engine']) !== 'INNODB'
            || strtolower((string)$tableOptions[0]['table_collation']) !== 'utf8mb4_unicode_ci') {
            $issues[] = "Existing table {$table} has incompatible engine or collation.";
        }
        complaint_migration_check_index($db,$table,'PRIMARY',['id'],true,$issues,true);
        if ($table === 'hostel_complaint_settings') {
            complaint_migration_check_column($tableColumns,$table,'updated_at',['datetime'],'NO','__current_timestamp__',$issues,true,null,'on update current_timestamp()',0);
            $ddl = complaint_migration_rows($db,"SHOW CREATE TABLE `hostel_complaint_settings`");
            $create = strtolower(preg_replace('/[`\s]+/','', (string)($ddl[0]['Create Table'] ?? '')));
            if (strpos($create,'constraintchk_hostel_complaint_settings_singletoncheck(id=1)') === false
                || strpos($create,'constraintchk_hostel_complaint_deadlinecheck(deadline_minutesbetween1and5760)') === false) {
                $issues[] = 'Existing settings table is missing or has incompatible CHECK constraints.';
            }
            $invalidSettings = complaint_migration_rows($db,
                'SELECT id,deadline_minutes FROM hostel_complaint_settings WHERE id<>1 OR deadline_minutes<1 OR deadline_minutes>5760');
            if ($invalidSettings) $issues[] = 'Existing settings data violates the singleton or deadline range.';
        } else {
            complaint_migration_check_column($tableColumns,$table,'id',['int(11)'],'NO','__no_default__',$issues,true,null,'auto_increment');
            complaint_migration_check_column($tableColumns,$table,'is_active',['tinyint(1)'],'NO','1',$issues,true);
            complaint_migration_check_column($tableColumns,$table,'updated_at',['datetime'],'NO','__current_timestamp__',$issues,true,null,'on update current_timestamp()',0);
            complaint_migration_check_index($db,$table,'uq_hostel_complaint_staff_username',['username'],true,$issues,true);
            complaint_migration_check_index($db,$table,'idx_hostel_complaint_staff_role_active',['role','is_active'],false,$issues,true);
        }
    }

    // These indexes are optional before migration, but an existing name must match exactly.
    complaint_migration_check_index($db,'hostel_complaints','idx_complaints_resolution_audit',['resolution_audit_id'],false,$issues,false);
    complaint_migration_check_index($db,'hostel_complaints','idx_complaints_assignment_queue',['assigned_role','status','response_due_at'],false,$issues,false);
    complaint_migration_check_index($db,'student_notifications','idx_staff_notifications_unread',['staff_id','notification_type','read_at'],false,$issues,false);

    $staffFk = complaint_migration_fk_rows($db,'student_notifications','staff_id');
    if ($staffFk && (count($staffFk)!==1 || $staffFk[0]['constraint_name']!=='fk_student_notifications_staff'
        || $staffFk[0]['referenced_table_schema']!==$currentSchema
        || $staffFk[0]['referenced_table_name']!=='hostel_complaint_staff' || $staffFk[0]['referenced_column_name']!=='id'
        || strtoupper((string)$staffFk[0]['delete_rule'])!=='SET NULL' || strtoupper((string)$staffFk[0]['update_rule'])!=='CASCADE')) {
        $issues[] = 'Existing staff notification foreign key is incompatible.';
    }
    $namedFk = complaint_migration_rows($db,"SELECT constraint_name FROM information_schema.table_constraints
        WHERE constraint_schema=DATABASE() AND table_name='student_notifications'
          AND constraint_name='fk_student_notifications_staff' AND constraint_type='FOREIGN KEY'");
    if ($namedFk && !$staffFk) $issues[] = 'Named staff foreign key exists on an unexpected column.';

    $namedConstraints = [
        ['chk_hostel_complaint_settings_singleton','hostel_complaint_settings','CHECK'],
        ['chk_hostel_complaint_deadline','hostel_complaint_settings','CHECK'],
        ['fk_student_notifications_staff','student_notifications','FOREIGN KEY'],
    ];
    foreach ($namedConstraints as [$name,$expectedTable,$expectedType]) {
        $rows = complaint_migration_rows($db,
            "SELECT table_name,constraint_type FROM information_schema.table_constraints
             WHERE constraint_schema=DATABASE() AND constraint_name='" . $db->real_escape_string($name) . "'");
        foreach ($rows as $constraint) {
            if ($constraint['table_name'] !== $expectedTable || strtoupper((string)$constraint['constraint_type']) !== $expectedType) {
                $issues[] = "Constraint name {$name} is already used by an incompatible schema object.";
            }
        }
    }

    return $issues;
}

if ($argc > 2 || ($argc === 2 && $argv[1] !== '--preflight' && $argv[1] !== '--apply')) {
    fwrite(STDERR, "Usage: php run_complaint_escalation_migration.php [--preflight|--apply]\n");
    exit(2);
}
$apply = isset($argv[1]) && $argv[1] === '--apply';
$configPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'hostel' . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'config.php';
$migrationPath = __DIR__ . DIRECTORY_SEPARATOR . 'complaint_escalation_migration.sql';
if (!is_file($configPath) || !is_readable($configPath)) { fwrite(STDERR, "Application config is unavailable.\n"); exit(3); }
require $configPath;
if (!isset($mysqli) || !($mysqli instanceof mysqli)) { fwrite(STDERR, "Application MySQLi connection unavailable.\n"); exit(4); }

$identity = $mysqli->query('SELECT DATABASE(),CURRENT_USER(),@@port,VERSION()');
if (!$identity) { fwrite(STDERR, "Database identity query failed.\n"); exit(5); }
$identityRow = $identity->fetch_row(); $identity->free();
$configuredUser = isset($dbuser) ? (string)$dbuser : '';
$configuredHost = isset($host) ? (string)$host : '';
$authenticatedParts = explode('@', (string)($identityRow[1] ?? ''), 2);
$authenticatedUser = $authenticatedParts[0] ?? '';
$authenticatedHost = $authenticatedParts[1] ?? '';
if (!$identityRow || $identityRow[0] !== 'hostel' || $configuredUser === ''
    || $configuredHost === '' || strcasecmp($authenticatedUser, $configuredUser) !== 0
    || strcasecmp($authenticatedHost, $configuredHost) !== 0 || (int)$identityRow[2] !== 3306) {
    fwrite(STDERR, "Database identity mismatch; migration was not run.\n"); exit(6);
}
if (!preg_match('/^(\d+\.\d+\.\d+)-MariaDB/i', (string)$identityRow[3], $version)
    || version_compare($version[1], '10.4.32', '<')) {
    fwrite(STDERR, "MariaDB 10.4.32 or later is required.\n"); exit(7);
}
if (!is_file($migrationPath) || !is_readable($migrationPath)) { fwrite(STDERR, "Migration file unavailable.\n"); exit(8); }
$sql = file_get_contents($migrationPath);
if ($sql === false || trim($sql) === '' || complaint_migration_has_use($sql)) { fwrite(STDERR, "Migration is empty or contains a forbidden USE statement.\n"); exit(9); }
$expectedMigrationHash = 'DDE5E4A0F695E14075F1F8FBC34974061407445FAB51DD6C26F0E0BE721364ED';
if (!hash_equals($expectedMigrationHash, strtoupper(hash('sha256', $sql)))) {
    fwrite(STDERR, "Migration file does not match the reviewed source hash; stopped.\n"); exit(9);
}
try { $issues = complaint_migration_check_schema($mysqli); }
catch (Throwable $e) { fwrite(STDERR, "Read-only schema preflight failed; stopped.\n"); exit(10); }
if ($issues) { foreach ($issues as $issue) fwrite(STDERR, $issue . "\n"); fwrite(STDERR, "Preflight found conflicts; stopped.\n"); exit(11); }
$parseError = null;
$statements = complaint_migration_split($sql, $parseError);
if ($parseError !== null) { fwrite(STDERR, $parseError . "\n"); exit(12); }
if (!$statements) { fwrite(STDERR, "No migration statements parsed.\n"); exit(12); }
$allowedStatementStarts = ['CREATE','INSERT','ALTER','SET','PREPARE','EXECUTE','DEALLOCATE','UPDATE'];
foreach ($statements as $index => $statement) {
    $keyword = complaint_migration_first_keyword($statement);
    if ($keyword === null || !in_array($keyword, $allowedStatementStarts, true)) {
        fwrite(STDERR, 'Unexpected non-SQL migration part at position ' . ($index + 1) . "; stopped.\n");
        exit(12);
    }
}
if (count($statements) !== 28) {
    fwrite(STDERR, 'Unexpected SQL statement count: expected 28, observed ' . count($statements) . ".\n");
    exit(12);
}
if (!$apply) { fwrite(STDOUT, 'Preflight passed for hostel; ' . count($statements) . " statements parsed. No migration SQL executed. Use --apply only after approval.\n"); exit(0); }

// DDL may auto-commit. Stop at the first failure and report progress; do not claim rollback.
$completed = 0;
foreach ($statements as $offset => $statement) {
    if (!$mysqli->query($statement)) {
        fwrite(STDERR, 'Migration failed at statement ' . ($offset + 1) . ' of ' . count($statements)
            . '; completed statements: ' . $completed . '. ' . $mysqli->error . "\n");
        fwrite(STDERR, "Stop; no automatic rollback, retry, or restore was attempted. First inspect schema and aggregate data read-only, including whether statement 2 inserted the settings row, statement 4 populated assigned_role defaults, and statement 28 backfilled deadlines. Then run a fresh no-apply preflight and review the partial state before proposing recovery. Do not blindly rerun or restore the full backup over the live database.\n");
        exit(13);
    }
    $completed++;
}
fwrite(STDOUT, "Migration completed in hostel.\n");
