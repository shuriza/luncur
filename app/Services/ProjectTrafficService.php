<?php

namespace App\Services;

use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ProjectTrafficService
{
    public const WINDOW_DAYS = 30;

    /** Maximum distinct paths retained for one project/day. */
    public const MAX_PATHS_PER_DAY = 1000;

    public const OTHER_PATH = '/__other__';

    public function recordPublicDocument(Project $project, string $path): void
    {
        $day = CarbonImmutable::now('UTC')->toDateString();
        $path = mb_substr('/'.ltrim($path, '/'), 0, 512);
        if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return;
        }

        // SPA fallback makes arbitrary extensionless URLs look like successful
        // documents. Keep analytics bounded so a bot cannot create an unlimited
        // number of rows by inventing paths for one day.
        $known = DB::table('project_traffic_days')
            ->where('project_id', $project->id)
            ->where('day', $day)
            ->where('path', $path)
            ->exists();

        if (! $known) {
            $pathCount = (int) DB::table('project_traffic_days')
                ->where('project_id', $project->id)
                ->where('day', $day)
                ->count();

            if ($pathCount >= self::MAX_PATHS_PER_DAY) {
                $path = self::OTHER_PATH;
            }
        }

        DB::table('project_traffic_days')->insertOrIgnore([
            'project_id' => $project->id,
            'day' => $day,
            'path' => $path,
            'views' => 0,
        ]);

        DB::table('project_traffic_days')
            ->where('project_id', $project->id)
            ->where('day', $day)
            ->where('path', $path)
            ->increment('views');
    }

    /**
     * @return array{
     *     days: int,
     *     totalViews: int,
     *     daily: list<array{date: string, views: int}>,
     *     topPages: list<array{path: string, views: int}>
     * }
     */
    public function summary(Project $project, int $days = self::WINDOW_DAYS): array
    {
        if (! in_array($days, [7, 30, 90], true)) {
            throw new \InvalidArgumentException('Rentang analytics hanya mendukung 7, 30, atau 90 hari.');
        }

        $today = CarbonImmutable::now('UTC')->startOfDay();
        $start = $today->subDays($days - 1);
        $dailyRows = DB::table('project_traffic_days')
            ->where('project_id', $project->id)
            ->whereBetween('day', [$start->toDateString(), $today->toDateString()])
            ->selectRaw('day, SUM(views) as views')
            ->groupBy('day')
            ->get();

        $byDay = [];
        foreach ($dailyRows as $row) {
            $byDay[(string) $row->day] = (int) $row->views;
        }

        $daily = [];
        for ($offset = 0; $offset < $days; $offset++) {
            $date = $start->addDays($offset)->toDateString();
            $daily[] = ['date' => $date, 'views' => $byDay[$date] ?? 0];
        }

        $topPages = array_values(DB::table('project_traffic_days')
            ->where('project_id', $project->id)
            ->whereBetween('day', [$start->toDateString(), $today->toDateString()])
            ->selectRaw('path, SUM(views) as views')
            ->groupBy('path')
            ->orderByDesc('views')
            ->orderBy('path')
            ->limit(10)
            ->get()
            ->map(fn ($row): array => ['path' => (string) $row->path, 'views' => (int) $row->views])
            ->values()
            ->all());

        return [
            'days' => $days,
            'totalViews' => array_sum($byDay),
            'daily' => $daily,
            'topPages' => $topPages,
        ];
    }

    /** @return list<array{path: string, views: int}> */
    public function exportTopPages(Project $project, int $days): array
    {
        if (! in_array($days, [7, 30, 90], true)) {
            throw new \InvalidArgumentException('Rentang analytics hanya mendukung 7, 30, atau 90 hari.');
        }

        $today = CarbonImmutable::now('UTC')->startOfDay();

        return array_values(DB::table('project_traffic_days')
            ->where('project_id', $project->id)
            ->whereBetween('day', [$today->subDays($days - 1)->toDateString(), $today->toDateString()])
            ->selectRaw('path, SUM(views) as views')
            ->groupBy('path')
            ->orderByDesc('views')
            ->orderBy('path')
            ->get()
            ->map(fn ($row): array => ['path' => (string) $row->path, 'views' => (int) $row->views])
            ->values()
            ->all());
    }

    /** @return list<array{day: string, path: string, views: int}> */
    public function exportRows(Project $project, int $days): array
    {
        if (! in_array($days, [7, 30, 90], true)) {
            throw new \InvalidArgumentException('Rentang analytics hanya mendukung 7, 30, atau 90 hari.');
        }

        $today = CarbonImmutable::now('UTC')->startOfDay();

        return array_values(DB::table('project_traffic_days')
            ->where('project_id', $project->id)
            ->whereBetween('day', [$today->subDays($days - 1)->toDateString(), $today->toDateString()])
            ->orderBy('day')
            ->orderBy('path')
            ->get(['day', 'path', 'views'])
            ->map(fn ($row): array => [
                'day' => (string) $row->day,
                'path' => (string) $row->path,
                'views' => (int) $row->views,
            ])
            ->all());
    }

    /**
     * Stream the same rows as {@see exportRows()} without materialising them.
     *
     * `project_traffic_days` holds one row per path per day, so a busy site over
     * ninety days is large enough that building the whole array before the CSV
     * is written — while the response is already streaming — risks running out
     * of memory for no reason. `lazyById` pages through the rows instead.
     *
     * @return \Generator<int, array{day: string, path: string, views: int}>
     */
    public function streamRows(Project $project, int $days): \Generator
    {
        if (! in_array($days, [7, 30, 90], true)) {
            throw new \InvalidArgumentException('Rentang analytics hanya mendukung 7, 30, atau 90 hari.');
        }

        $today = CarbonImmutable::now('UTC')->startOfDay();

        $rows = DB::table('project_traffic_days')
            ->where('project_id', $project->id)
            ->whereBetween('day', [$today->subDays($days - 1)->toDateString(), $today->toDateString()])
            ->orderBy('day')
            ->orderBy('path');

        foreach ($rows->lazyById(1000) as $row) {
            yield [
                'day' => (string) $row->day,
                'path' => (string) $row->path,
                'views' => (int) $row->views,
            ];
        }
    }
}
