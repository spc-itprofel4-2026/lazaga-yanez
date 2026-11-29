<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class ModelGenerate extends BaseCommand
{
    protected $group = 'Model Driven';
    protected $name = 'model:generate';
    protected $description = 'Generates code from a platform independent model file.';
    protected $usage = 'model:generate <modelfile> [target] [marksfile]';
    protected $arguments = [
        'modelfile' => 'Path of the model file, for example app/PIM/weather_reading.json',
        'target'    => 'ci4 (migration and model class) or sql (a SQL script). Default: ci4',
        'marksfile' => 'Optional marking JSON file (.marks.json or .marksB.json)',
    ];

    // Mapping rules for the target ci4: model type => [database type, size]
    private array $ci4Types = [
        'text'         => ['VARCHAR', 255],
        'longtext'     => ['TEXT', null],
        'wholenumber'  => ['INT', 11],
        'decimal'      => ['DECIMAL', '10,2'],
        'yesno'        => ['TINYINT', 1],
        'date'         => ['DATE', null],
        'datetime'     => ['DATETIME', null],
    ];

    // Mapping rules for the target sql: model type => SQL type
    private array $sqlTypes = [
        'text'         => 'VARCHAR(255)',
        'longtext'     => 'TEXT',
        'wholenumber'  => 'INT',
        'decimal'      => 'DECIMAL(10,2)',
        'yesno'        => 'TINYINT(1)',
        'date'         => 'DATE',
        'datetime'     => 'DATETIME',
    ];

    private array $textTypes = ['text', 'longtext'];

    public function run(array $params)
    {
        $file = $params[0] ?? null;
        $target = $params[1] ?? 'ci4';
        $marksFile = $params[2] ?? null;

        if ($file === null || ! is_file(ROOTPATH . $file)) {
            CLI::error('Model file not found. Example: app/PIM/weather_reading.json');
            return;
        }

        if (! in_array($target, ['ci4', 'sql'], true)) {
            CLI::error('The target must be ci4 or sql.');
            return;
        }

        $model = json_decode((string) file_get_contents(ROOTPATH . $file), true);

        $error = $this->check($model);
        if ($error !== null) {
            CLI::error($error);
            return;
        }

        // Load and validate marking file
        $marks = [];
        $markErrors = [];

        if ($marksFile !== null) {
            if (! is_file(ROOTPATH . $marksFile)) {
                CLI::error("Marking file not found: {$marksFile}");
                return;
            }

            $marksContent = (string) file_get_contents(ROOTPATH . $marksFile);
            $marks = json_decode($marksContent, true);

            if ($marks === null) {
                CLI::error("Marking file is not valid JSON: {$marksFile}");
                return;
            }

            $markErrors = $this->validateMarks($model, $marks, []);
            if ($markErrors !== []) {
                foreach ($markErrors as $error) {
                    CLI::error($error);
                }
                return;
            }
        } else {
            // Try loading default marking file: same name as model but .marks.json
            $defaultMarksFile = str_replace('.json', '.marks.json', $file);
            if (is_file(ROOTPATH . $defaultMarksFile)) {
                $marksContent = (string) file_get_contents(ROOTPATH . $defaultMarksFile);
                $marks = json_decode($marksContent, true);

                if ($marks !== null && is_array($marks)) {
                    $markErrors = $this->validateMarks($model, $marks, []);
                    if ($markErrors !== []) {
                        foreach ($markErrors as $error) {
                            CLI::error($error);
                        }
                        return;
                    }
                }
            }
        }

        $entity = $model['entity'];
        // Apply tableName mark if present
        $tableNameOverride = null;
        if (is_array($marks)) {
            foreach ($marks as $mark) {
                if ($mark['mark'] === 'tableName' && $mark['target'] === $entity) {
                    $tableNameOverride = $mark['value'] ?? null;
                    break;
                }
            }
        }

        $table = $tableNameOverride ?? ($this->snake($entity) . 's');

        $fields = [];
        foreach ($model['fields'] as $f) {
            $fields[] = [
                'column'   => $this->snake($f['name']),
                'type'     => $f['type'],
                'required' => ! empty($f['required']),
            ];
        }

        // Build a map of field name -> field info for mark validation
        $fieldMap = [];  // column name -> type
        $fieldNames = []; // snake_case field names
        foreach ($fields as $f) {
            $fieldNames[] = $f['column'];
            $fieldMap[$f['column']] = $f['type'];
        }

        // Apply marks to determine final column definitions
        $sizeOverrides = [];   // field -> size value
        $uniqueFields = [];    // fields marked as unique

        if (is_array($marks)) {
            foreach ($marks as $mark) {
                $target = $mark['target'] ?? '';
                $markType = $mark['mark'] ?? '';
                $markValue = $mark['value'] ?? null;

                if ($markType === 'tableName' && $target === $entity) {
                    // tableName already applied above
                } elseif ($markType === 'unique') {
                    // Validate target is a field name
                    if (in_array($target, $fieldNames, true)) {
                        $uniqueFields[] = $target;
                    } else {
                        CLI::error("The mark unique is on {$target} which is not a field in the model.");
                        return;
                    }
                } elseif ($markType === 'size') {
                    // Validate target is a text field
                    if (isset($fieldMap[$target]) && in_array($fieldMap[$target], $textTypes, true)) {
                        // Must be integer 1-255
                        if (is_int($markValue) && $markValue >= 1 && $markValue <= 255) {
                            $sizeOverrides[$target] = $markValue;
                        } else {
                            CLI::error("size mark value must be an integer between 1 and 255 for target {$target}.");
                            return;
                        }
                    } else {
                        $type = $fieldMap[$target] ?? 'unknown';
                        CLI::error("size can only be used on a text field, but {$target} is of type {$type}.");
                        return;
                    }
                }
            }
        }

        if ($target === 'sql') {
            $this->makeSql($table, $fields, $sizeOverrides, $uniqueFields);
        } else {
            $this->makeMigration($entity, $table, $fields, $sizeOverrides, $uniqueFields);
            $this->makeModelClass($entity, $table, $fields);
        }
    }

    // Validates all marks before writing any generated files.
    // Returns an array of error messages, or empty array if valid.
    private function validateMarks(array $model, array $marks, array $existingErrors): array
    {
        $errors = $existingErrors;
        $validMarks = ['tableName', 'unique', 'size'];
        $textTypes = ['text', 'longtext'];

        // Build field name list (snake_case)
        $fieldNames = [];
        foreach ($model['fields'] as $f) {
            $name = $f['name'] ?? '';
            if ($name) {
                $fieldNames[] = $this->snake($name);
            }
        }

        // Check for duplicate marks on the same target
        $targetCounts = [];
        foreach ($marks as $mark) {
            $target = $mark['target'] ?? '';
            $markName = $mark['mark'] ?? '';

            // Check valid mark name
            if (! in_array($markName, $validMarks)) {
                $errors[] = "Invalid mark name: {$markName}. Use one of: " . implode(', ', $validMarks) . ".";
            }

            // Check duplicate on same target
            $count = ($targetCounts[$target] ?? 0) + 1;
            $targetCounts[$target] = $count;
            if ($count > 1) {
                $errors[] = "Duplicate mark {$markName} on target {$target}.";
            }

            if ($markName === 'size') {
                $value = $mark['value'] ?? '';

                // Check if target is a text field
                if (! in_array($target, $fieldNames)) {
                    $errors[] = "size can only be used on a text field, but {$target} is not a field.";
                } else {
                    // Find the field's original type from the PIM
                    $fieldType = '';
                    foreach ($model['fields'] as $f) {
                        if ($this->snake($f['name']) === $target) {
                            $fieldType = $f['type'] ?? '';
                            break;
                        }
                    }
                    if (! in_array($fieldType, $textTypes)) {
                        $errors[] = "size can only be used on a text field, but {$target} is of type {$fieldType}.";
                    }
                }

                // Check size value range (only if no text field error)
                $hasTextError = false;
                foreach ($errors as $e) {
                    if (str_contains($e, "size can only be used on a text field")) {
                        $hasTextError = true;
                        break;
                    }
                }
                if (! $hasTextError && (! is_int($value) || $value < 1 || $value > 255)) {
                    $errors[] = "size mark value must be an integer between 1 and 255.";
                }
            }

            if ($markName === 'unique') {
                if (! in_array($target, $fieldNames)) {
                    $errors[] = "The mark unique is on {$target} which is not a field in the model.";
                }
            }
        }

        return $errors;
    }

    private function snake(string $name): string
    {
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }

    private function makeMigration(string $entity, string $table, array $fields, array $sizeOverrides = [], array $uniqueFields = []): void
    {
        $lines = " 'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],\n";
        foreach ($fields as $f) {
            [$dbType, $size] = $this->ci4Types[$f['type']];
            $part = "'type' => '{$dbType}'";

            // Apply size override if present for text fields
            $columnName = $f['column'];
            if (isset($sizeOverrides[$columnName])) {
                $constraint = $sizeOverrides[$columnName];
                $part .= ", 'constraint' => " . $constraint;
            } elseif ($size !== null) {
                $part .= ", 'constraint' => " . $size;
            }

            $part .= ", 'null' => " . ($f['required'] ? 'false' : 'true');

            // Add unique key if this field is marked as unique
            if (in_array($columnName, $uniqueFields, true)) {
                $part .= ", 'unique' => true";
            }

            $lines .= " '{$f['column']}' => [{$part}],\n";
        }

        $class = "Create{$entity}Table";
        $code = "<?php\n\nnamespace App\\Database\\Migrations;\n\n"
            . "use CodeIgniter\\Database\\Migration;\n\n"
            . "class {$class} extends Migration\n{\n    public function up()\n    {\n"
            . "        \$this->forge->addField([\n{$lines}        ]);\n"
            . "        \$this->forge->addKey('id', true);\n";

        // Add unique keys if any
        if (! empty($uniqueFields)) {
            $code .= "        // Unique indexes from marking files\n";
            foreach ($uniqueFields as $uniqueField) {
                $code .= "        \$this->forge->addKey('{$uniqueField}', true);\n";
            }
        }

        $code .= "        \$this->forge->createTable('{$table}');\n    }\n\n"
            . "    public function down()\n    {\n"
            . "        \$this->forge->dropTable('{$table}');\n    }\n}\n";

        $folder = APPPATH . 'Database/Migrations/';
        $old = glob($folder . "*_{$class}.php");
        $path = $old ? $old[0] : $folder . date('Y-m-d-His') . "_{$class}.php";
        file_put_contents($path, $code);
        CLI::write('Wrote ' . str_replace(ROOTPATH, '', $path), 'green');
    }

    private function makeModelClass(string $entity, string $table, array $fields): void
    {
        $names = array_map(fn ($f) => "'" . $f['column'] . "'", $fields);
        $allowed = implode(', ', $names);
        $code = "<?php\n\nnamespace App\\Models;\n\nuse CodeIgniter\\Model;\n\n"
            . "class {$entity}Model extends Model\n{\n"
            . "    protected \$table = '{$table}';\n"
            . "    protected \$primaryKey = 'id';\n"
            . "    protected \$allowedFields = [{$allowed}];\n}\n";
        $path = APPPATH . "Models/{$entity}Model.php";
        file_put_contents($path, $code);
        CLI::write('Wrote ' . str_replace(ROOTPATH, '', $path), 'green');
    }

    private function makeSql(string $table, array $fields, array $sizeOverrides = [], array $uniqueFields = []): void
    {
        $rows = [' id INT AUTO_INCREMENT PRIMARY KEY'];
        foreach ($fields as $f) {
            $columnName = $f['column'];
            $type = $this->sqlTypes[$f['type']];

            // Apply size override for text fields
            if (isset($sizeOverrides[$columnName])) {
                $type = "VARCHAR({$sizeOverrides[$columnName]})";
            }

            $null = $f['required'] ? ' NOT NULL' : '';
            // Add UNIQUE if field is marked as unique
            $uniqueClause = '';
            if (in_array($columnName, $uniqueFields, true)) {
                $uniqueClause = ' UNIQUE';
            }

            $rows[] = ' ' . $f['column'] . ' ' . $type . $uniqueClause . $null;
        }
        $folder = WRITEPATH . 'generated/';
        if (! is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        $path = $folder . "{$table}.sql";
        $body = implode(",\n", $rows);
        file_put_contents($path, "CREATE TABLE {$table} (\n{$body}\n);\n");
        CLI::write('Wrote ' . str_replace(ROOTPATH, '', $path), 'green');

        // Print mark applied messages
        if (! empty($sizeOverrides)) {
            foreach ($sizeOverrides as $field => $size) {
                CLI::write("Mark applied: size={$size} on {$field}", 'green');
            }
        }
        if (! empty($uniqueFields)) {
            foreach ($uniqueFields as $field) {
                CLI::write("Mark applied: unique on {$field}", 'green');
            }
        }
    }
}