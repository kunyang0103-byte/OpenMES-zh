<?php

namespace App\Services\Execution\Import;

class StaffingExcelParser
{
    private const HEADERS = [
        'number' => '/^(?:序号|岗位编号|岗号)$/u', 'name' => '/^(?:岗位名称|岗位|工序名称|工位名称)$/u',
        'headcount' => '/^(?:岗位)?(?:定员|人数)/u', 'personnel' => '/^(?:作业人员|人员(?:姓名|名单)?|员工(?:姓名)?|姓名|操作人(?:员)?)/u',
        'responsibilities' => '/^(?:岗位(?:操作内容|职责)|操作内容|工作职责|职责)/u',
        'key_points' => '/^(?:关键(?:操作)?要点|操作要点|作业要点|要点)/u',
        'self_checks' => '/^(?:质量)?自检/u', 'safety_notes' => '/^安全/u',
        'qualifications' => '/^(?:上岗要求|资质要求|技能要求)/u',
        'cross_role' => '/^(?:跨岗|兼岗|协作)(?!(?:人员|名单|姓名)$)/u',
        'cross_role_personnel' => '/^(?:跨岗|兼岗|协作)(?:人员|名单|姓名)$/u',
    ];

    private const PPE = ['防割手套', '安全帽', '防砸鞋', '绝缘手套', '绝缘鞋', '护目镜', '防静电手环', '防护围裙', '口罩'];

    private const SIGNATURE = '/^(?:编制(?:人)?|审核(?:人)?|批准(?:人)?|复核(?:人)?|签字|签名|作业人员|人员姓名|姓名|(?:跨岗|兼岗|协作)(?:人员|名单|姓名))\s*[:：]/u';

    public function __construct(private XlsxWorkbookReader $reader) {}

    public function parse(string $path, int|string|null $sheet = null): array
    {
        return $this->parseSheets($this->reader->read($path, $sheet));
    }

    public function parseSheets(array $sheets): array
    {
        $results = [];
        foreach ($sheets as $sheet) {
            $columns = [];
            $posts = [];
            $footer = [];
            $crossRole = [];
            $names = [];
            foreach ($sheet['rows'] as $rowNo => $row) {
                $candidate = WorksheetCells::columns($row, self::HEADERS);
                if (isset($candidate['number'], $candidate['name'], $candidate['headcount'])) {
                    $columns = $candidate;

                    continue;
                }
                foreach (array_unique($row) as $value) {
                    if (preg_match(self::SIGNATURE, (string) $value)) {
                        $this->collectNames(preg_replace(self::SIGNATURE, '', (string) $value), $names);
                    }
                }
                if ($columns === []) {
                    continue;
                }
                $number = WorksheetCells::text($row, $columns['number']);
                $name = WorksheetCells::text($row, $columns['name']);
                $headcount = WorksheetCells::text($row, $columns['headcount']);
                if (! preg_match('/^(?:[A-Z]+[-_]?)?\d+(?:\.0+)?$/iD', $number) || $name === '') {
                    foreach (array_unique($row) as $value) {
                        $value = trim((string) $value);
                        if (preg_match('/跨岗|兼岗|协作|调配|轮岗|替岗|监护|持证|电工证|定员|备注|说明|培训/u', $value)
                            && ! preg_match(self::SIGNATURE, $value)) {
                            $footer[] = $value;
                        }
                    }

                    continue;
                }
                $this->collectNames(WorksheetCells::text($row, $columns['personnel'] ?? null), $names);
                $this->collectNames(WorksheetCells::text($row, $columns['cross_role_personnel'] ?? null), $names);
                $post = ['post_no' => $number, 'post_name' => $name,
                    'role_headcount' => preg_match('/^(\d+)(?:\.0+)?\s*人?$/uD', $headcount, $match) ? (int) $match[1] : null];
                foreach (['responsibilities', 'key_points', 'self_checks', 'safety_notes', 'qualifications'] as $key) {
                    $post[$key] = WorksheetCells::text($row, $columns[$key] ?? null);
                }
                $note = WorksheetCells::text($row, $columns['cross_role'] ?? null);
                if ($note !== '') {
                    $crossRole[] = $note;
                }
                $posts[$rowNo] = $post;
            }

            $posts = array_map(function (array $post) use ($names) {
                $post = array_map(fn ($value) => is_string($value) ? $this->redact($value, $names) : $value, $post);
                $text = implode("\n", $post);

                return [...$post,
                    'ppe' => array_values(array_filter(self::PPE, fn ($item) => str_contains($text, $item))),
                    'required_certifications' => str_contains($text, '电工证') ? ['电工证'] : [],
                    'min_operators' => preg_match('/(?:不得少于|至少)\s*[2２二两]\s*[名人]|双人(?:作业|操作|监护)|一人操作[\s、，,；;]*一人监护/u', $text) ? 2 : 1,
                ];
            }, array_values($posts));
            $crossRole = [...$crossRole, ...array_filter($footer, fn ($note) => preg_match('/跨岗|兼岗|协作|调配|轮岗|替岗/u', $note))];
            $results[] = [
                'name' => $sheet['name'], 'posts' => $posts, 'post_count' => count($posts),
                'cross_role_notes' => $this->notes($crossRole, $names), 'footer_notes' => $this->notes($footer, $names),
            ];
        }

        return ['sheets' => $results, 'summary' => [
            'sheet_count' => count($results), 'post_count' => array_sum(array_column($results, 'post_count')),
        ]];
    }

    private function collectNames(string $value, array &$names): void
    {
        $value = preg_replace('/[（(][^）)]*[）)]/u', '', $value);
        foreach (preg_split('/[、,，;；\/／+＋&＆|\r\n]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            foreach (preg_split('/(?<=\p{Han})[\s　]+(?=\p{Han})/u', trim($part)) as $name) {
                if (preg_match('/^(?:\p{Han}{2,5}|[A-Z][A-Za-z.-]*(?: [A-Z][A-Za-z.-]*){0,3})$/uD', $name)) {
                    $names[$name] = true;
                }
            }
        }
    }

    private function redact(string $value, array $names): string
    {
        return trim(strtr($value, array_fill_keys(array_keys($names), '[人员]')));
    }

    private function notes(array $notes, array $names): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($note) => $this->redact($note, $names), $notes))));
    }
}
