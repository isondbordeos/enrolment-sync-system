<?php

declare(strict_types=1);

namespace App\Import\Store;

use App\Import\Deletion;
use App\Import\RowResult;
use Illuminate\Database\Connection;
use RuntimeException;

final class ResultBuffer
{
    private const int BATCH_SIZE = 1000;

    private $file;

    public function __construct()
    {
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Could not create a temporary file for import results.');
        }
        $this->file = $file;
    }

    public function add(RowResult $row): void
    {
        $this->write([
            't' => 'row',
            'line' => $row->line,
            'action' => $row->action->value,
            'reason' => $row->reason->value,
            'message' => $row->message,
            'raw' => $row->raw,
        ]);
    }

    public function addDeletion(Deletion $deletion): void
    {
        $this->write(['t' => 'del', ...$deletion->toArray()]);
    }

    public function saveTo(Connection $db, string $importId): void
    {
        rewind($this->file);

        $rows = [];
        $deletions = [];
        $position = 0;

        while (($line = fgets($this->file)) !== false) {
            $item = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            if ($item['t'] === 'row') {
                $rows[] = [
                    'import_id' => $importId,
                    'line' => $item['line'],
                    'action' => $item['action'],
                    'reason' => $item['reason'],
                    'message' => $item['message'],
                    'raw' => json_encode($item['raw'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ];
            } else {
                $deletions[] = [
                    'import_id' => $importId,
                    'position' => ++$position,
                    'email' => $item['email'],
                    'first_name' => $item['first_name'],
                    'last_name' => $item['last_name'],
                    'course_code' => $item['course_code'],
                    'role' => $item['role'],
                    'status' => $item['status'],
                    'deleted' => $item['deleted'],
                    'removes_person' => $item['removes_person'],
                    'message' => $item['message'],
                ];
            }

            $this->insertIfFull($db, 'import_rows', $rows);
            $this->insertIfFull($db, 'import_deletions', $deletions);
        }

        if ($rows !== []) {
            $db->table('import_rows')->insert($rows);
        }
        if ($deletions !== []) {
            $db->table('import_deletions')->insert($deletions);
        }
    }

    public function __destruct()
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
    }

    private function write(array $item): void
    {
        fwrite($this->file, json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
    }

    private function insertIfFull(Connection $db, string $table, array &$batch): void
    {
        if (count($batch) === self::BATCH_SIZE) {
            $db->table($table)->insert($batch);
            $batch = [];
        }
    }
}
