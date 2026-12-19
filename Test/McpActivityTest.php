<?php
require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use KanboardTests\units\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Model\GroupMemberModel;
use Kanboard\Model\GroupModel;
use Kanboard\Model\ProjectGroupRoleModel;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\ProjectUserRoleModel;
use Kanboard\Model\SubtaskModel;
use Kanboard\Model\TaskCreationModel;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Pulse\Model\ActivitySource;
use Kanboard\Plugin\Pulse\Model\HeatmapBuilder;
use Kanboard\Plugin\Pulse\Model\McpActivity;
use Kanboard\Plugin\Pulse\Model\PulseService;

class McpActivityTest extends Base
{
    private int $alice;  // manages Website
    private int $bob;    // member of Website and Ops
    private int $vera;   // viewer of Website
    private int $gina;   // manages Website through a group
    private int $out;    // in no project
    private int $p1;
    private int $p2;
    private int $t1;
    private bool $agentsTable = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['logger'] = $this->createMock(\Psr\Log\LoggerInterface::class);
        $this->container['configModel']->save(['application_timezone' => 'UTC']);
        $users = new UserModel($this->container);
        $this->alice = $users->create(['username' => 'alice', 'name' => 'Alice Example']);
        $this->bob = $users->create(['username' => 'bob', 'name' => 'Bob Example']);
        $this->vera = $users->create(['username' => 'vera']);
        $this->gina = $users->create(['username' => 'gina']);
        $this->out = $users->create(['username' => 'out']);
        $projects = new ProjectModel($this->container);
        $this->p1 = $projects->create(['name' => 'Website']);
        $this->p2 = $projects->create(['name' => 'Ops']);
        $roles = new ProjectUserRoleModel($this->container);
        $roles->addUser($this->p1, $this->alice, Role::PROJECT_MANAGER);
        $roles->addUser($this->p1, $this->bob, Role::PROJECT_MEMBER);
        $roles->addUser($this->p1, $this->vera, Role::PROJECT_VIEWER);
        $roles->addUser($this->p2, $this->bob, Role::PROJECT_MEMBER);
        $gid = (new GroupModel($this->container))->create('leads');
        (new GroupMemberModel($this->container))->addUser($gid, $this->gina);
        (new ProjectGroupRoleModel($this->container))->addGroup($this->p1, $gid, Role::PROJECT_MANAGER);
        $this->t1 = (new TaskCreationModel($this->container))->create(['project_id' => $this->p1, 'title' => 'A']);
        $this->container['db']->table('project_activities')->remove();
    }

    private function loginAs(int $userId): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($userId));
        $this->container['memoryCache']->flush();
    }

    /** One counted event, $daysAgo at noon UTC (or at an exact time). */
    private function event(int $userId, int $projectId, int $daysAgo = 1, string $name = 'comment.create', ?int $ts = null): void
    {
        $this->container['db']->table('project_activities')->insert([
            'project_id' => $projectId, 'task_id' => $this->t1, 'creator_id' => $userId, 'event_name' => $name,
            'date_creation' => $ts ?? strtotime($this->day($daysAgo).' 12:00:00 UTC'), 'data' => '{}',
        ]);
    }

    private function timer(int $userId, float $hours, int $daysAgo): void
    {
        $subtask = (new SubtaskModel($this->container))->create(['task_id' => $this->t1, 'title' => 'S']);
        $end = strtotime($this->day($daysAgo).' 12:00:00 UTC');
        $this->container['db']->table('project_activities')->eq('event_name', 'subtask.create')->remove();
        $this->container['db']->table('subtask_time_tracking')->insert([
            'subtask_id' => $subtask, 'user_id' => $userId, 'start' => $end - 60, 'end' => $end, 'time_spent' => $hours,
        ]);
    }

    private function day(int $daysAgo): string
    {
        return gmdate('Y-m-d', strtotime("-$daysAgo days"));
    }

    private function windowStart(): string
    {
        return HeatmapBuilder::range(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))['start'];
    }

    private function person(array $args = []): array
    {
        return $this->decoded((new McpActivity($this->container))->personActivity($args));
    }

    private function project(array $args = []): array
    {
        return $this->decoded((new McpActivity($this->container))->projectActivity($args + ['project_id' => $this->p1]));
    }

    private function decoded(array $result): array
    {
        return json_decode(json_encode($result, JSON_THROW_ON_ERROR), true);
    }

    private function assertDenied(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException $e) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertInvalid(string $message, callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    /** Agents' version_1 DDL, run from the Agents plugin's own schema file. */
    private function agent(int $ownerId, string $username): int
    {
        if (! class_exists('\Kanboard\Plugin\Agents\Model\AgentTable')) {
            $this->markTestSkipped('Agents plugin is not autoloadable');
        }
        if (! $this->agentsTable) {
            require_once __DIR__.'/../../Agents/Schema/Sqlite.php';
            \Kanboard\Plugin\Agents\Schema\version_1($this->container['db']->getConnection());
            $this->agentsTable = true;
        }
        $id = (new UserModel($this->container))->create(['username' => $username]);
        (new \Kanboard\Plugin\Agents\Model\AgentTable($this->container))->insert($ownerId, $id, 'bot');
        return $id;
    }

    // Catches: summing a different window, losing hours, or counting an event twice.
    public function testFullWindowMatchesThePages(): void
    {
        foreach ([0, 1, 1, 40, 200] as $daysAgo) {
            $this->event($this->alice, $this->p1, $daysAgo);
        }
        $this->event($this->alice, $this->p1, 40, 'task.create');
        $this->event($this->bob, $this->p1, 3, 'task.close');
        $this->event($this->bob, $this->p2, 3);
        $this->timer($this->alice, 1.5, 40);
        $this->timer($this->bob, 0.25, 2);
        $this->loginAs($this->alice);
        $service = new PulseService($this->container);
        $full = ['start_date' => $this->windowStart()];

        foreach ([
            [$service->userGraphs($this->alice, null, null), $this->person($full)],
            [$service->projectGraphs($this->alice, $this->p1), $this->project($full)],
        ] as [$page, $result]) {
            $this->assertSame(array_column($page['graphs'], 'user_id'), array_column($result['people'], 'user_id'));
            foreach ($page['graphs'] as $i => $graph) {
                $person = $result['people'][$i];
                $this->assertSame($graph['name'], $person['name']);
                $this->assertSame(array_sum(array_column($graph['types'], 'count')), $person['events']);
                $this->assertEqualsWithDelta(array_sum(array_column($graph['types'], 'hours')), $person['hours'], 0.001);
                $this->assertEqualsWithDelta($graph['total'], array_sum(array_column($person['projects'], 'weight')), 0.001);
                $this->assertSame(count(array_filter($graph['days'], fn ($d) => $d['n'] > 0)), $person['active_days']);
            }
        }
    }

    // Catches: a range that is ignored or off by a day, and days without activity in the list.
    public function testRangeSumsAndDays(): void
    {
        foreach ([1, 1, 2, 10, 45] as $daysAgo) {
            $this->event($this->alice, $this->p1, $daysAgo);
        }
        $this->event($this->alice, $this->p1, 2, 'task.create');
        $this->timer($this->alice, 1.5, 2);
        $this->loginAs($this->alice);

        $month = $this->person();
        $this->assertSame($this->day(29), $month['start_date']);
        $this->assertSame($this->day(0), $month['end_date']);
        $this->assertSame('UTC', $month['timezone']);
        $this->assertSame($this->windowStart(), $month['available_from']);
        $this->assertNull($month['project_id']);
        $this->assertSame(5, $month['people'][0]['events']);
        $this->assertSame(3, $month['people'][0]['active_days']);

        $two = $this->person(['start_date' => $this->day(2), 'end_date' => $this->day(1)]);
        $this->assertSame([
            'user_id' => $this->alice, 'name' => 'Alice Example', 'is_agent' => false, 'events' => 4, 'hours' => 1.5, 'active_days' => 2,
            'types' => ['task' => 1, 'comment' => 3],
            'projects' => [['project_id' => $this->p1, 'name' => 'Website', 'weight' => 5.5]],
        ], $two['people'][0]);
        $this->assertSame([$this->day(2), $this->day(1)], array_column($two['days'], 'date'));
        $this->assertSame(['task' => 1, 'comment' => 1], $two['days'][0]['types']);
        $this->assertSame(1.5, $two['days'][0]['hours']);
        $this->assertSame(2, $two['days'][0]['events']);

        $one = $this->person(['start_date' => $this->day(10), 'end_date' => $this->day(10)]);
        $this->assertSame(1, $one['people'][0]['events']);
        // Only an end: the 30 days that finish on it, not a range that starts after it ends.
        $this->assertSame($this->day(69), $this->person(['end_date' => $this->day(40)])['start_date']);
        // Never before the window.
        $this->assertSame($this->windowStart(), $this->person(['end_date' => $this->windowStart()])['start_date']);
        $this->assertSame([], $this->person(['start_date' => $this->day(5), 'end_date' => $this->day(4)])['days']);
    }

    // Catches: recomputing the shade from the asked range. The page compares with the whole year.
    public function testLevelDoesNotDependOnTheRange(): void
    {
        foreach ([1 => 1, 50 => 5, 60 => 9, 70 => 12, 80 => 20] as $daysAgo => $events) {
            for ($i = 0; $i < $events; $i++) {
                $this->event($this->alice, $this->p1, $daysAgo);
            }
        }
        $this->loginAs($this->alice);
        $level = fn (array $args) => array_column($this->person($args)['days'], 'level', 'date')[$this->day(1)];
        $this->assertSame(1, $level(['start_date' => $this->windowStart()]));
        $this->assertSame(1, $level(['start_date' => $this->day(1)]));
        $this->assertSame(4, array_column($this->person(['start_date' => $this->windowStart()])['days'], 'level', 'date')[$this->day(80)]);
    }

    // Catches: a missing self/owner/admin rule on person.
    public function testPersonRoles(): void
    {
        $this->assertDenied(fn () => $this->person());

        foreach ([$this->alice, $this->bob, $this->vera, $this->gina] as $userId) {
            $this->loginAs($userId);
            $this->assertSame([$userId], array_column($this->person()['people'], 'user_id'));
            $this->assertSame([$userId], array_column($this->person(['user_id' => $userId])['people'], 'user_id'));
        }
        // Managing a project the other person works in is not enough.
        $this->loginAs($this->alice);
        $this->assertDenied(fn () => $this->person(['user_id' => $this->bob]));
        $this->assertDenied(fn () => $this->person(['user_id' => 999]));

        $this->loginAs(1);
        $this->assertSame([$this->bob], array_column($this->person(['user_id' => $this->bob])['people'], 'user_id'));
    }

    // Catches: a missing manager rule on project.
    public function testProjectRoles(): void
    {
        $this->event($this->bob, $this->p1);
        $this->assertDenied(fn () => $this->project());
        foreach ([$this->alice, $this->gina, 1] as $userId) {
            $this->loginAs($userId);
            $this->assertSame([$this->bob], array_column($this->project()['people'], 'user_id'), "user $userId");
        }
        foreach ([$this->bob, $this->vera, $this->out] as $userId) {
            $this->loginAs($userId);
            $this->assertDenied(fn () => $this->project());
            $this->assertDenied(fn () => $this->project(['user_id' => $userId]));
        }
        // Managing one project does not open another.
        $this->loginAs($this->alice);
        $this->assertDenied(fn () => $this->project(['project_id' => $this->p2]));
    }

    // Catches: copying the page's behaviour, where a foreign project filter silently means "all projects".
    public function testForeignProjectIsRefusedNotWidened(): void
    {
        $this->event($this->alice, $this->p1);
        $this->event($this->bob, $this->p1);
        $this->event($this->bob, $this->p2);
        $this->loginAs($this->alice);
        $this->assertDenied(fn () => $this->person(['project_id' => $this->p2]));
        $this->assertDenied(fn () => $this->person(['project_id' => 999]));
        $this->loginAs($this->out);
        $this->assertDenied(fn () => $this->person(['project_id' => $this->p1]));

        $this->loginAs($this->bob);
        $result = $this->person(['project_id' => $this->p2]);
        $this->assertSame($this->p2, $result['project_id']);
        $this->assertSame(1, $result['people'][0]['events']);
        $this->assertSame(2, $this->person()['people'][0]['events']);
    }

    // Catches: an admin reading a made-up "#999", and an unknown id telling a non-admin anything.
    public function testUnknownIds(): void
    {
        $this->loginAs(1);
        $this->assertInvalid('No user 999', fn () => $this->person(['user_id' => 999]));
        $this->assertInvalid('No project 999', fn () => $this->person(['project_id' => 999]));
        $this->assertInvalid('No project 999', fn () => $this->project(['project_id' => 999]));
        $this->assertInvalid('No user 999', fn () => $this->project(['user_id' => 999]));

        $this->loginAs($this->alice);
        $this->assertDenied(fn () => $this->project(['project_id' => 999]));
        // A manager gets the same answer for an unknown id as for someone with nothing in this project.
        $unknown = $this->project(['user_id' => 999]);
        $this->assertSame([], $unknown['people']);
        $this->assertSame($unknown, $this->project(['user_id' => $this->out]));
    }

    public function testProjectRanksByTheAskedRangeAndNarrowsToOnePerson(): void
    {
        $this->event($this->alice, $this->p1, 1);
        $this->event($this->alice, $this->p1, 2);
        foreach ([1, 60, 60, 60] as $daysAgo) {
            $this->event($this->bob, $this->p1, $daysAgo);
        }
        $this->event(1, $this->p1, 60);
        $this->loginAs($this->alice);

        $month = $this->project();
        $this->assertSame([$this->alice, $this->bob], array_column($month['people'], 'user_id'));
        $this->assertArrayNotHasKey('days', $month);
        $this->assertSame([$this->bob, $this->alice, 1], array_column($this->project(['start_date' => $this->windowStart()])['people'], 'user_id'));

        $one = $this->project(['user_id' => $this->bob]);
        $this->assertSame([$this->bob], array_column($one['people'], 'user_id'));
        $this->assertSame([$this->day(1)], array_column($one['days'], 'date'));
    }

    // Catches: agents mixed into people by default, or dropped without being counted.
    public function testAgentsAreOptInForPerson(): void
    {
        $bot = $this->agent($this->alice, 'alice-bot');
        $foreign = $this->agent($this->bob, 'bob-bot');
        $this->event($this->alice, $this->p1);
        $this->event($bot, $this->p1);
        $this->event($bot, $this->p2); // a project Alice cannot see
        $this->loginAs($this->alice);

        $default = $this->person();
        $this->assertSame([$this->alice], array_column($default['people'], 'user_id'));
        $this->assertSame(1, $default['agents_left_out']);

        $all = $this->person(['include_agents' => true]);
        $this->assertSame([$this->alice => false, $bot => true], array_column($all['people'], 'is_agent', 'user_id'));
        $this->assertSame(0, $all['agents_left_out']);
        $this->assertSame(1, $all['people'][1]['events'], 'only projects the owner can see');

        $named = $this->person(['user_id' => $bot]);
        $this->assertSame([$bot], array_column($named['people'], 'user_id'));
        $this->assertTrue($named['people'][0]['is_agent']);
        $this->assertCount(1, $named['days']);
        $this->assertDenied(fn () => $this->person(['user_id' => $foreign]));
        $this->assertDenied(fn () => $this->person(['user_id' => $bot, 'project_id' => $this->p2]));

        // An agent asking about itself needs no flag.
        $this->loginAs($bot);
        $this->assertSame([$bot], array_column($this->person()['people'], 'user_id'));
    }

    public function testAgentsAreOptInForProject(): void
    {
        $bot = $this->agent($this->bob, 'bob-bot');
        $this->event($bot, $this->p1);
        $this->event($bot, $this->p1);
        $this->event($this->bob, $this->p1);
        $this->loginAs($this->alice);

        $default = $this->project();
        $this->assertSame([$this->bob], array_column($default['people'], 'user_id'));
        $this->assertSame(1, $default['agents_left_out']);
        $this->assertSame([$bot, $this->bob], array_column($this->project(['include_agents' => true])['people'], 'user_id'));
        $this->assertSame([$bot], array_column($this->project(['user_id' => $bot])['people'], 'user_id'));
        $this->assertSame(0, $this->project(['user_id' => $bot])['agents_left_out']);
    }

    public function testWithoutAgentsTableEveryoneIsAPerson(): void
    {
        $this->event($this->bob, $this->p1);
        $this->loginAs($this->alice);
        $result = $this->project();
        $this->assertFalse($result['people'][0]['is_agent']);
        $this->assertSame(0, $result['agents_left_out']);
    }

    // Catches: loose parsing (2026-02-31 rolls over) and a silently clamped range.
    public function testBadDatesAreRefusedWithTheWindow(): void
    {
        $this->loginAs($this->alice);
        $before = gmdate('Y-m-d', strtotime($this->windowStart().' -1 day'));
        foreach ([
            ['start_date' => '2026-02-31'], ['start_date' => '2026-2-1'], ['start_date' => 'yesterday'], ['end_date' => ''],
            ['start_date' => $this->day(1), 'end_date' => $this->day(2)],
            ['start_date' => $before], ['end_date' => gmdate('Y-m-d', strtotime('+1 day'))],
        ] as $args) {
            $this->assertInvalid($this->windowStart(), fn () => $this->person($args));
            $this->assertInvalid($this->day(0), fn () => $this->project($args));
        }
        // Permission comes first, so a bad date tells an outsider nothing.
        $this->loginAs($this->out);
        $this->assertDenied(fn () => $this->project(['start_date' => 'x']));
    }

    // Catches: days cut in the server's timezone instead of the caller's.
    public function testDaysFollowTheCallersTimezone(): void
    {
        $this->event($this->alice, $this->p1, 0, 'comment.create', strtotime($this->day(5).' 02:30:00 UTC'));
        $this->loginAs($this->alice);
        $this->assertSame([$this->day(5)], array_column($this->person()['days'], 'date'));

        (new UserModel($this->container))->update(['id' => $this->alice, 'timezone' => 'America/New_York']);
        $this->loginAs($this->alice);
        $result = $this->person();
        $this->assertSame('America/New_York', $result['timezone']);
        $this->assertSame([$this->day(6)], array_column($result['days'], 'date'));
    }

    public function testPeopleAreBounded(): void
    {
        $users = new UserModel($this->container);
        for ($i = 0; $i < 101; $i++) {
            $this->event($users->create(['username' => "u$i"]), $this->p1);
        }
        $this->loginAs($this->alice);
        $this->assertCount(50, $this->project()['people']);
        $hundred = $this->project(['limit' => 100]);
        $this->assertCount(100, $hundred['people']);
        $this->assertTrue($hundred['truncated']);
        $this->assertCount(100, $this->project(['limit' => 500])['people'], 'the hard maximum holds without the schema');
    }

    // Catches: unbounded text from a third-party source, names or projects.
    public function testTextTypesAndProjectsAreBounded(): void
    {
        $long = str_repeat('é', 250);
        (new UserModel($this->container))->update(['id' => $this->alice, 'name' => $long]);
        $projects = new ProjectModel($this->container);
        $roles = new ProjectUserRoleModel($this->container);
        $rows = [];
        for ($i = 0; $i < 21; $i++) {
            $pid = $projects->create(['name' => $long]);
            $roles->addUser($pid, $this->alice, Role::PROJECT_MEMBER);
            $rows[] = ['user_id' => $this->alice, 'project_id' => $pid, 'ts' => time() - 60, 'type' => "kind$i", 'count' => 1, 'hours' => 0];
        }
        foreach (['x', 'y'] as $end) {
            $rows[] = ['user_id' => $this->alice, 'project_id' => $this->p1, 'ts' => time() - 60, 'type' => str_repeat('a', 60).$end, 'count' => 2, 'hours' => 0];
        }
        $source = new class($rows) implements ActivitySource {
            public function __construct(private array $rows) {}
            public function types(): array { return []; }
            public function fetch(array $userIds, array $projectIds, int $from, int $to): array { return $this->rows; }
        };
        $this->container['hook']->on('pulse:sources', fn () => $source);
        $this->loginAs($this->alice);

        $result = $this->person(['start_date' => $this->day(1)]);
        $person = $result['people'][0];
        $this->assertSame(str_repeat('é', 200), $person['name']);
        $this->assertSame(25, $person['events'], 'the total still covers what the lists leave out');
        $this->assertCount(20, $person['types']);
        $this->assertSame(4, $person['types'][str_repeat('a', 40)], 'keys that meet after the cut are added up');
        $this->assertCount(20, $person['projects']);
        $this->assertSame($this->p1, $person['projects'][0]['project_id'], 'heaviest first');
        $this->assertSame(str_repeat('é', 200), $person['projects'][1]['name']);
        $this->assertTrue($result['truncated']);
        $this->assertCount(20, $result['days'][0]['types']);
    }

    // Catches: any write behind a read-only token.
    public function testWritesNothing(): void
    {
        $this->event($this->alice, $this->p1);
        $this->loginAs($this->alice);
        $pdo = $this->container['db']->getConnection();
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN);
        $dump = fn () => array_map(fn ($table) => $pdo->query("SELECT * FROM \"$table\"")->fetchAll(\PDO::FETCH_ASSOC), $tables);
        $before = $dump();
        $this->person();
        $this->project(['include_agents' => true]);
        $this->assertSame($before, $dump());
    }
}
