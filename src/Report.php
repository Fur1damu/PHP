<?php
declare(strict_types=1);

namespace Worktime;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class Report
{
    public function __construct(private Database $db, private Ledger $ledger, private Calendar $calendar, private Clock $clock)
    {
    }

    public function read(array $actor, array $query): array
    {
        $department = (int)$this->ledger->manager($actor)['id'];
        $this->ledger->reconcileDepartment($department);
        $startText = $query['start'] ?? $this->calendar->format($this->clock->now(), 'Y-m-01\T00:00');
        [, $next] = $this->calendar->monthBounds($this->calendar->month($this->clock->now()));
        $endText = $query['end'] ?? $this->calendar->format($next, 'Y-m-d\TH:i');
        $startOffset = Input::text($query['start_offset'] ?? null, 6, false);
        $endOffset = Input::text($query['end_offset'] ?? null, 6, false);
        $start = $this->calendar->local(Input::text($startText, 19), $startOffset);
        $end = $this->calendar->local(Input::text($endText, 19), $endOffset);
        if ($end <= $start) {
            throw new Problem(422, 'Конец периода должен быть позже начала.');
        }
        $filter = isset($query['user_id']) && $query['user_id'] !== '' ? Input::id($query['user_id']) : null;
        $people = $this->db->all(
            'SELECT DISTINCT u.id,u.name FROM users u WHERE EXISTS (
                SELECT 1 FROM department_assignments a WHERE a.user_id=u.id AND a.department_id=?
             ) OR EXISTS (SELECT 1 FROM timesheets s WHERE s.user_id=u.id AND s.department_id=?) ORDER BY u.name,u.id',
            [$department, $department]
        );
        if ($filter !== null && !in_array($filter, array_map('intval', array_column($people, 'id')), true)) {
            throw new Problem(403, 'Сотрудник не относится к истории этого отдела.');
        }
        $from = Calendar::sql($start);
        $to = Calendar::sql($end);
        $selection = $filter !== null ? ' AND s.user_id=?' : '';
        $parameters = [$from, $to, $department, $actor['id'], $actor['auth_version'], $to, $from];
        if ($filter !== null) {
            $parameters[] = $filter;
        }
        $rows = $this->db->all(
            'SELECT s.user_id,u.name,s.month,t.id AS task_id,t.title,s.status,
             SUM(TIMESTAMPDIFF(SECOND,GREATEST(e.started_at,?),LEAST(e.ended_at,?))) AS seconds
             FROM time_entries e JOIN timesheets s ON s.id=e.timesheet_id JOIN tasks t ON t.id=e.task_id
             JOIN departments d ON d.id=s.department_id JOIN users m ON m.id=d.manager_id JOIN users u ON u.id=s.user_id
             WHERE s.department_id=? AND m.id=? AND m.auth_version=? AND m.status=\'active\' AND m.must_change=0
             AND e.removed=0 AND e.started_at<? AND e.ended_at>?' . $selection .
            ' GROUP BY s.user_id,u.name,s.month,t.id,t.title,s.status ORDER BY u.name,s.user_id,s.month,t.title,t.id',
            $parameters
        );
        $now = Calendar::sql($this->clock->now());
        $upper = min($now, $to);
        $seconds = (int)array_sum(array_column($rows, 'seconds'));
        $runs = [];
        if ($upper > $from) {
            $params = [$department, $actor['id'], $actor['auth_version'], $upper];
            if ($filter !== null) {
                $params[] = $filter;
            }
            $runs = $this->db->all(
                "SELECT u.name,t.title,r.started_at FROM timer_runs r JOIN tasks t ON t.id=r.task_id
                 JOIN departments d ON d.id=t.department_id JOIN users m ON m.id=d.manager_id JOIN users u ON u.id=r.user_id
                 WHERE d.id=? AND m.id=? AND m.auth_version=? AND m.status='active' AND m.must_change=0 AND r.is_open=1 AND r.started_at<?"
                . ($filter !== null ? ' AND r.user_id=?' : '') . ' ORDER BY u.name,r.id', $params
            );
        }
        return compact('rows', 'runs', 'seconds', 'people', 'filter', 'startText', 'endText', 'startOffset', 'endOffset');
    }

    public function export(array $data): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Учтённое время');
        $sheet->fromArray([['Сотрудник','Месяц','Задача','Табель','Длительность']]);
        $rowNumber = 2;
        foreach ($data['rows'] as $row) {
            $sheet->setCellValueExplicit('A' . $rowNumber, $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B' . $rowNumber, substr($row['month'], 0, 7), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('C' . $rowNumber, $row['title'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('D' . $rowNumber, $row['status'] === 'review' ? 'На согласовании' : Labels::status($row['status']), DataType::TYPE_STRING);
            $sheet->setCellValue('E' . $rowNumber, $row['seconds'] / 86400);
            $rowNumber++;
        }
        $sheet->setCellValue('D' . $rowNumber, 'Итого');
        $sheet->setCellValue('E' . $rowNumber, $data['seconds'] / 86400);
        $sheet->getStyle('E2:E' . $rowNumber)->getNumberFormat()->setFormatCode('[h]:mm:ss');
        foreach (['A' => 25, 'B' => 14, 'C' => 46, 'D' => 21, 'E' => 18] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->getStyle('A1:E1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        $runs = $book->createSheet()->setTitle('Открытые таймеры');
        $runs->fromArray([['Сотрудник','Задача','Начало (' . $this->calendar->zone->getName() . ')']]);
        foreach ($data['runs'] as $index => $run) {
            $rowNumber = $index + 2;
            $runs->setCellValueExplicit('A' . $rowNumber, $run['name'], DataType::TYPE_STRING);
            $runs->setCellValueExplicit('B' . $rowNumber, $run['title'], DataType::TYPE_STRING);
            $runs->setCellValueExplicit('C' . $rowNumber, $this->calendar->format(Calendar::unix($run['started_at'])), DataType::TYPE_STRING);
        }
        foreach (['A' => 25, 'B' => 46, 'C' => 36] as $column => $width) {
            $runs->getColumnDimension($column)->setWidth($width);
        }
        $runs->getStyle('A1:C1')->getFont()->setBold(true);
        $writer = new Xlsx($book);
        $file = tmpfile();
        if (!$file) {
            throw new \RuntimeException('Не удалось подготовить выгрузку.');
        }
        try {
            $writer->save(stream_get_meta_data($file)['uri']);
            rewind($file);
            if (PHP_SAPI !== 'cli') {
                header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                header('Content-Disposition: attachment; filename="worktime.xlsx"');
            }
            fpassthru($file);
        } finally {
            fclose($file);
            $book->disconnectWorksheets();
        }
    }
}
