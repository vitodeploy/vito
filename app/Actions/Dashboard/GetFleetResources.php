<?php

namespace App\Actions\Dashboard;

use App\Models\Metric;
use App\Models\Project;
use App\Models\Server;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use stdClass;

/**
 * @phpstan-type Peak array{value: float, server: string}
 * @phpstan-type Series array{
 *     generated_at: string,
 *     range: string,
 *     servers: int,
 *     points: list<array{at: string, cpu: ?float, memory: ?float, disk: ?float}>,
 *     peak: array{cpu: ?Peak, memory: ?Peak, disk: ?Peak},
 *     sparklines: array<int, list<?float>>,
 * }
 */
class GetFleetResources
{
    public const DEFAULT_RANGE = '24h';

    public const RANGES = [
        '24h' => ['window' => 86400, 'bucket' => 1800, 'ttl' => 300],
        '7d' => ['window' => 604800, 'bucket' => 10800, 'ttl' => 900],
    ];

    private const METRICS = ['cpu', 'memory', 'disk'];

    public function range(mixed $input): string
    {
        return is_string($input) && isset(self::RANGES[$input]) ? $input : self::DEFAULT_RANGE;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(Project $project, string $range): array
    {
        $series = $this->series($project, $this->range($range));
        unset($series['sparklines']);

        return $series;
    }

    /**
     * @return array<int, list<?float>>
     */
    public function sparklines(Project $project): array
    {
        return $this->series($project, self::DEFAULT_RANGE)['sparklines'];
    }

    public static function cacheKey(int $projectId, string $range): string
    {
        return "dashboard:{$projectId}:resources:{$range}";
    }

    /**
     * @return Series
     */
    private function series(Project $project, string $range): array
    {
        return Cache::remember(
            self::cacheKey($project->id, $range),
            self::RANGES[$range]['ttl'],
            fn (): array => $this->build($project, $range),
        );
    }

    /**
     * @return Series
     */
    private function build(Project $project, string $range): array
    {
        ['window' => $window, 'bucket' => $bucket] = self::RANGES[$range];
        $now = now();
        $from = $now->copy()->subSeconds($window);
        $buckets = intdiv($window, $bucket);

        $names = Server::query()->where('project_id', $project->id)->pluck('name', 'id');
        $rows = $this->rows($project, $from, $bucket, $buckets);
        $byBucket = $rows->groupBy('bucket');

        $points = [];
        for ($index = 0; $index < $buckets; $index++) {
            $bucketRows = $byBucket->get($index, collect());
            $points[] = [
                'at' => $from->copy()->addSeconds($index * $bucket)->toIso8601String(),
                'cpu' => $this->average($bucketRows, 'cpu'),
                'memory' => $this->average($bucketRows, 'memory'),
                'disk' => $this->average($bucketRows, 'disk'),
            ];
        }

        return [
            'generated_at' => $now->toIso8601String(),
            'range' => $range,
            'servers' => $rows->unique('server_id')->count(),
            'points' => $points,
            'peak' => [
                'cpu' => $this->peak($rows, 'cpu', $names),
                'memory' => $this->peak($rows, 'memory', $names),
                'disk' => $this->peak($rows, 'disk', $names),
            ],
            'sparklines' => $range === self::DEFAULT_RANGE ? $this->cpuByServer($rows, $buckets) : [],
        ];
    }

    /**
     * @return Collection<int, stdClass>
     */
    private function rows(Project $project, Carbon $from, int $bucket, int $buckets): Collection
    {
        $start = $from->format('Y-m-d H:i:s');

        return Metric::query()
            ->toBase()
            ->select('server_id')
            ->selectRaw(
                "min((strftime('%s', created_at) - strftime('%s', ?)) / {$bucket}, {$buckets} - 1) as bucket",
                [$start],
            )
            ->selectRaw('avg(cpu_usage_percent) as cpu')
            ->selectRaw('avg(memory_used * 100.0 / nullif(memory_total, 0)) as memory')
            ->selectRaw('avg(disk_used * 100.0 / nullif(disk_total, 0)) as disk')
            ->whereIn('server_id', Server::query()->select('id')->where('project_id', $project->id))
            ->where('created_at', '>=', $start)
            ->groupBy('server_id', 'bucket')
            ->get()
            ->map(function (stdClass $row): stdClass {
                foreach (self::METRICS as $metric) {
                    $row->{$metric} = $row->{$metric} === null ? null : (float) $row->{$metric};
                }

                return $row;
            });
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     */
    private function average(Collection $rows, string $metric): ?float
    {
        $average = $rows->avg($metric);

        return $average === null ? null : round((float) $average, 1);
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @param  Collection<int, string>  $names
     * @return ?Peak
     */
    private function peak(Collection $rows, string $metric, Collection $names): ?array
    {
        $row = $rows->whereNotNull($metric)->sortByDesc($metric)->first();

        return $row === null ? null : [
            'value' => round($row->{$metric}, 1),
            'server' => (string) $names->get($row->server_id),
        ];
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @return array<int, list<?float>>
     */
    private function cpuByServer(Collection $rows, int $buckets): array
    {
        $sparklines = [];

        foreach ($rows as $row) {
            $sparklines[$row->server_id] ??= array_fill(0, $buckets, null);
            $sparklines[$row->server_id][$row->bucket] = $row->cpu === null ? null : round($row->cpu, 1);
        }

        return $sparklines;
    }
}
