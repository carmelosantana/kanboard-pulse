<?php

namespace Kanboard\Plugin\Pulse\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Core\Controller\AccessForbiddenException;

/**
 * The two activity pages as data for McpServer, which has already signed the caller in. Read-only
 * tokens may call these, so nothing here writes. Scope comes from ScopeResolver, as on the pages.
 */
class McpActivity extends Base
{
    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 100;
    private const MAX_PROJECTS = 20;
    private const MAX_TYPES = 20;
    private const MAX_TYPE_KEY = 40;
    private const MAX_NAME = 200;
    private const DEFAULT_DAYS = 30;

    /** One person: the caller, an agent they own, or anyone for an app admin. */
    public function personActivity(array $args): array
    {
        $viewerId = $this->viewerId();
        $targetId = $args['user_id'] ?? $viewerId;
        $projectId = $args['project_id'] ?? null;
        try {
            $scope = (new ScopeResolver($this->container))->forUserPage($viewerId, $targetId, $projectId);
        } catch (AccessForbiddenException) {
            throw new AccessDeniedException();
        }
        // The page widens a foreign project filter to every visible project. An agent would read that
        // total as one project's, so it is refused here. Every project is visible to an admin.
        if ($projectId !== null && $scope['project_ids'] !== [$projectId]) {
            throw $this->userSession->isAdmin() ? new \InvalidArgumentException("No project $projectId.") : new AccessDeniedException();
        }
        $this->requireUser($targetId);
        $range = $this->range($args);

        $data = (new PulseService($this->container))->userGraphs($viewerId, $targetId, $projectId);
        $owned = array_diff($scope['user_ids'], [$targetId]);

        return $this->report($args, $range, $data, $targetId, $projectId, $owned);
    }

    /** Everyone active in one project, busiest first, for its managers and app admins. */
    public function projectActivity(array $args): array
    {
        $viewerId = $this->viewerId();
        $projectId = $args['project_id'];
        $userId = $args['user_id'] ?? null;
        try {
            (new ScopeResolver($this->container))->forProjectPage($viewerId, $projectId);
        } catch (AccessForbiddenException) {
            throw new AccessDeniedException();
        }
        // Only an admin gets this far with an unknown project. A manager naming an unknown user gets
        // the same empty answer as for a user with no activity here.
        if (empty($this->projectModel->getById($projectId))) {
            throw new \InvalidArgumentException("No project $projectId.");
        }
        if ($userId !== null && $this->userSession->isAdmin()) {
            $this->requireUser($userId);
        }
        $range = $this->range($args);

        $data = (new PulseService($this->container))->projectGraphs($viewerId, $projectId);
        if ($userId !== null) {
            $data['graphs'] = array_values(array_filter($data['graphs'], fn ($graph) => $graph['user_id'] === $userId));
        }

        return $this->report($args, $range, $data, $userId, $projectId, [], true);
    }

    /**
     * One graph's totals between two dates, inclusive.
     *
     * @return array{events:int, hours:float, weight:float, active_days:int, types:array<string,int>, projects:array<int,float>, days:array<string,array>}
     */
    public static function sum(array $graph, string $start, string $end): array
    {
        $sum = ['events' => 0, 'hours' => 0.0, 'weight' => 0.0, 'active_days' => 0, 'types' => [], 'projects' => [], 'days' => []];
        foreach ($graph['days'] as $date => $day) {
            if ($date < $start || $date > $end || $day['n'] <= 0) {
                continue;
            }
            $types = array_column(array_map(
                fn ($type, $totals) => [(string) $type, $totals['count']], array_keys($day['types']), $day['types']
            ), 1, 0);
            $events = array_sum($types);
            $hours = array_sum(array_column($day['types'], 'hours'));
            $sum['events'] += $events;
            $sum['hours'] += $hours;
            $sum['weight'] += $day['n'];
            $sum['active_days']++;
            foreach ($types as $type => $count) {
                $sum['types'][$type] = ($sum['types'][$type] ?? 0) + $count;
            }
            foreach ($day['projects'] as $pid => $weight) {
                $sum['projects'][$pid] = ($sum['projects'][$pid] ?? 0.0) + $weight;
            }
            $sum['days'][$date] = ['events' => $events, 'hours' => $hours, 'level' => $day['level'], 'types' => $types];
        }

        return $sum;
    }

    /**
     * @param array{start:string, end:string, timezone:string, available_from:string} $range
     * @param list<int> $ownedAgentIds agents already known from the scope
     */
    private function report(array $args, array $range, array $data, ?int $singleId, ?int $projectId, array $ownedAgentIds, bool $ranked = false): array
    {
        $agents = array_flip([...$ownedAgentIds, ...$this->agentIds(array_column($data['graphs'], 'user_id'))]);
        $rows = array_map(fn ($graph) => [$graph, self::sum($graph, $range['start'], $range['end'])], $data['graphs']);
        if ($ranked) {
            $rows = array_filter($rows, fn ($row) => $row[1]['weight'] > 0);
            usort($rows, fn ($a, $b) => [$b[1]['weight'], $a[0]['user_id']] <=> [$a[1]['weight'], $b[0]['user_id']]);
        }
        $everyone = count($rows);
        if (($args['include_agents'] ?? false) !== true) {
            // Someone asked for by id is answered whether or not they are an agent.
            $rows = array_values(array_filter($rows, fn ($row) => $row[0]['user_id'] === $singleId || ! isset($agents[$row[0]['user_id']])));
        }
        $limit = max(1, min(self::MAX_LIMIT, (int) ($args['limit'] ?? self::DEFAULT_LIMIT)));
        $truncated = count($rows) > $limit;

        $people = [];
        $days = [];
        foreach (array_slice($rows, 0, $limit) as [$graph, $sum]) {
            $truncated = $truncated || count($sum['projects']) > self::MAX_PROJECTS || count($sum['types']) > self::MAX_TYPES;
            uksort($sum['projects'], fn ($a, $b) => [$sum['projects'][$b], $a] <=> [$sum['projects'][$a], $b]);
            $projects = [];
            foreach (array_slice($sum['projects'], 0, self::MAX_PROJECTS, true) as $pid => $weight) {
                $projects[] = [
                    'project_id' => $pid,
                    'name' => mb_substr((string) ($data['projects'][$pid] ?? '#'.$pid), 0, self::MAX_NAME),
                    'weight' => round($weight, 2),
                ];
            }
            $people[] = [
                'user_id' => $graph['user_id'],
                'name' => mb_substr($graph['name'], 0, self::MAX_NAME),
                'is_agent' => isset($agents[$graph['user_id']]),
                'events' => $sum['events'],
                'hours' => round($sum['hours'], 2),
                'active_days' => $sum['active_days'],
                'types' => self::types($sum['types']),
                'projects' => $projects,
            ];
            if ($graph['user_id'] === $singleId) {
                foreach ($sum['days'] as $date => $day) {
                    $days[] = [
                        'date' => $date, 'events' => $day['events'], 'hours' => round($day['hours'], 2),
                        'level' => $day['level'], 'types' => self::types($day['types']),
                    ];
                }
            }
        }

        return [
            'start_date' => $range['start'],
            'end_date' => $range['end'],
            'timezone' => $range['timezone'],
            'available_from' => $range['available_from'],
            'project_id' => $projectId,
            'people' => $people,
        ] + ($singleId === null ? [] : ['days' => $days]) + [
            'agents_left_out' => $everyone - count($rows),
            'truncated' => $truncated,
        ];
    }

    /** Event counts by type in the page's order. A third-party source picks its own keys, so they are bounded. */
    private static function types(array $counts): object
    {
        $types = [];
        foreach ($counts as $type => $count) {
            if ($count > 0) {
                $key = mb_substr((string) $type, 0, self::MAX_TYPE_KEY);
                $types[$key] = ($types[$key] ?? 0) + $count;
            }
        }
        uksort($types, fn ($a, $b) => HeatmapBuilder::typeRank((string) $a) <=> HeatmapBuilder::typeRank((string) $b));

        return (object) array_slice($types, 0, self::MAX_TYPES, true);
    }

    /** @return array{start:string, end:string, timezone:string, available_from:string} */
    private function range(array $args): array
    {
        $timezone = $this->timezoneModel->getCurrentTimezone();
        $now = new \DateTimeImmutable('now', new \DateTimeZone($timezone));
        $first = HeatmapBuilder::range($now)['start'];
        $last = $now->format('Y-m-d');

        $end = $args['end_date'] ?? $last;
        $start = $args['start_date'] ?? null;
        if (self::isDate($end) && $start === null) {
            $start = max($first, (new \DateTimeImmutable($end))->modify('-'.(self::DEFAULT_DAYS - 1).' days')->format('Y-m-d'));
        }
        if (! self::isDate($end) || ! self::isDate($start) || $start > $end || $start < $first || $end > $last) {
            throw new \InvalidArgumentException("Dates must be YYYY-MM-DD from $first to $last, with start_date not after end_date.");
        }

        return ['start' => $start, 'end' => $end, 'timezone' => $timezone, 'available_from' => $first];
    }

    private static function isDate(mixed $value): bool
    {
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function viewerId(): int
    {
        if (! $this->userSession->isLogged()) {
            throw new AccessDeniedException();
        }

        return (int) $this->userSession->getId();
    }

    private function requireUser(int $userId): void
    {
        if (empty($this->userModel->getById($userId))) {
            throw new \InvalidArgumentException("No user $userId.");
        }
    }

    /**
     * Which of these users are agents; none without the Agents plugin or its table.
     *
     * @return list<int>
     */
    private function agentIds(array $userIds): array
    {
        $class = '\Kanboard\Plugin\Agents\Model\AgentTable';
        if ($userIds === [] || ! class_exists($class) || ! method_exists($class, 'agentIds')) {
            return [];
        }
        try {
            return (new $class($this->container))->agentIds($userIds);
        } catch (\Throwable) {
            return [];
        }
    }
}
