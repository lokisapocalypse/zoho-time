<?php

declare(strict_types=1);

namespace ZohoTime\Tests\Application;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZohoTime\Application\LogProjectTimeRequest;
use ZohoTime\Application\LogTimeRequest;
use ZohoTime\Application\TimeEntryService;
use ZohoTime\Domain\BillingPolicy;
use ZohoTime\Domain\Duration;
use ZohoTime\Domain\Issue;
use ZohoTime\Domain\NotBillableException;
use ZohoTime\Domain\Project;
use ZohoTime\Domain\Task;
use ZohoTime\Domain\TaskNameTooLongException;
use ZohoTime\Domain\TaskNotFoundException;
use ZohoTime\Tests\Fakes\FakeIssueRepository;
use ZohoTime\Tests\Fakes\FakeProjectRepository;
use ZohoTime\Tests\Fakes\FakeTaskRepository;
use ZohoTime\Tests\Fakes\FakeTimeEntryRepository;

/**
 * Tests preparing and logging time on issues.
 */
final class TimeEntryServiceTest extends TestCase
{
    private FakeTaskRepository $tasks;

    private FakeTimeEntryRepository $entries;

    private TimeEntryService $service;

    private DateTimeImmutable $today;

    private Project $site;

    private Project $research;

    /**
     * Set up a billable bluebird-www issue and an unbilled studio-www one.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $issues = new FakeIssueRepository();
        $issues->add(
            new Issue('acme-studio', 'bluebird-www', 39, 'Nightly database backups', 'https://example.test/39'),
            ['client-bluebird']
        );
        $issues->add(
            new Issue('acme-studio', 'bluebird-www', 40, str_repeat('Long title ', 10), 'https://example.test/40'),
            ['client-bluebird']
        );
        $issues->add(new Issue('acme-studio', 'studio-www', 54, 'Blog', 'https://example.test/54'), []);

        $issues->add(new Issue('acme-studio', 'robin-www', 7, 'Gallery', 'https://example.test/7'), ['client-bluebird']);

        $projects = new FakeProjectRepository();
        $projects->add(new Project('p5', 'robin-www'));
        $this->site = new Project('p1', 'bluebird-www');
        $projects->add($this->site);
        $projects->add(new Project('p2', 'studio-www'));
        $this->research = new Project('p3', 'Bluebird Research');
        $projects->add($this->research);
        $projects->add(new Project('p4', 'Studio Internal'));

        $this->tasks = new FakeTaskRepository();
        $this->entries = new FakeTimeEntryRepository();
        $this->service = new TimeEntryService(
            $issues,
            $projects,
            $this->tasks,
            $this->entries,
            new BillingPolicy(['harbor-clinic'], ['client-bluebird'], ['Bluebird Research'], ['robin-www'])
        );
        $this->today = new DateTimeImmutable('2026-10-01');
    }

    /**
     * Check that preparing an entry saves nothing.
     *
     * @return void
     */
    public function testPreparingSavesNothing(): void
    {
        $prepared = $this->service->prepare(
            new LogTimeRequest('bluebird-www#39', new Duration(65), $this->today),
            $this->today
        );

        $this->assertTrue($prepared->createsTask());
        $this->assertSame('Nightly database backups', $prepared->entry()->task()->name());
        $this->assertSame('Nightly database backups', $prepared->entry()->notes());
        $this->assertSame('bluebird-www', $prepared->entry()->task()->project()->name());
        $this->assertSame(75, $prepared->entry()->duration()->minutes());
        $this->assertSame([], $this->tasks->saved);
        $this->assertSame([], $this->entries->saved);
    }

    /**
     * Check that time on an unbilled repo is logged as not billed, and on other repos as billable.
     *
     * @return void
     */
    public function testLogsUnbilledRepositoriesAsNotBilled(): void
    {
        $unbilled = $this->service->log(
            new LogTimeRequest('robin-www#7', new Duration(40), $this->today),
            $this->today
        );
        $billed = $this->service->prepare(
            new LogTimeRequest('bluebird-www#39', new Duration(40), $this->today),
            $this->today
        );

        $this->assertSame('e1', $unbilled->entry()->id());
        $this->assertFalse($unbilled->entry()->isBillable());
        $this->assertTrue($billed->entry()->isBillable());
    }

    /**
     * Check that logging creates the issue's task, then the entry on it.
     *
     * @return void
     */
    public function testLoggingCreatesTheTaskAndTheEntry(): void
    {
        $saved = $this->service->log(
            new LogTimeRequest('bluebird-www#39', new Duration(65), $this->today),
            $this->today
        );

        $this->assertCount(1, $this->tasks->saved);
        $this->assertSame('t1', $saved->entry()->task()->id());
        $this->assertSame('e1', $saved->entry()->id());
    }

    /**
     * Check that a second entry reuses the task and warns about the earlier one that day.
     *
     * @return void
     */
    public function testReusesTheTaskAndWarnsAboutSameDayEntries(): void
    {
        $this->service->log(
            new LogTimeRequest('bluebird-www#39', new Duration(40), $this->today),
            $this->today
        );

        $prepared = $this->service->prepare(
            new LogTimeRequest('bluebird-www#39', new Duration(30), $this->today),
            $this->today
        );

        $this->assertFalse($prepared->createsTask());
        $this->assertCount(1, $prepared->sameDayEntries());
        $this->assertSame(45, $prepared->sameDayEntries()[0]->duration()->minutes());
    }

    /**
     * Check that issues in repositories that aren't billed are refused before anything is saved.
     *
     * @return void
     */
    public function testRefusesIssuesThatAreNotBillable(): void
    {
        $this->expectException(NotBillableException::class);

        try {
            $this->service->log(
                new LogTimeRequest('studio-www#54', new Duration(60), $this->today),
                $this->today
            );
        } finally {
            $this->assertSame([], $this->tasks->saved);
            $this->assertSame([], $this->entries->saved);
        }
    }

    /**
     * Check that time can go on an existing task, found by name ignoring case, without creating one.
     *
     * @return void
     */
    public function testLogsOnAnExistingTask(): void
    {
        $this->tasks->save(new Task(null, $this->site, 'Monthly maintenance'));

        $saved = $this->service->log(
            new LogTimeRequest('bluebird-www#39', new Duration(30), $this->today, 'monthly MAINTENANCE'),
            $this->today
        );

        $this->assertFalse($saved->createsTask());
        $this->assertSame('t1', $saved->entry()->task()->id());
        $this->assertCount(1, $this->tasks->saved);
        $this->assertSame('Nightly database backups', $saved->entry()->notes());
    }

    /**
     * Check that an existing task can be named by its ID.
     *
     * @return void
     */
    public function testFindsAnExistingTaskById(): void
    {
        $this->tasks->save(new Task(null, $this->site, 'Monthly maintenance'));

        $prepared = $this->service->prepare(
            new LogTimeRequest('bluebird-www#39', new Duration(30), $this->today, 't1'),
            $this->today
        );

        $this->assertSame('Monthly maintenance', $prepared->entry()->task()->name());
    }

    /**
     * Check that an unknown existing task is refused rather than created.
     *
     * @return void
     */
    public function testRefusesAnUnknownExistingTask(): void
    {
        $this->expectException(TaskNotFoundException::class);

        try {
            $this->service->log(
                new LogTimeRequest('bluebird-www#39', new Duration(30), $this->today, 'Nope'),
                $this->today
            );
        } finally {
            $this->assertSame([], $this->tasks->saved);
            $this->assertSame([], $this->entries->saved);
        }
    }

    /**
     * Check that a repository's tasks are listed from its project.
     *
     * @return void
     */
    public function testListsARepositorysTasks(): void
    {
        $this->tasks->save(new Task(null, $this->site, 'Monthly maintenance'));

        $tasks = $this->service->tasksFor('bluebird-www');

        $this->assertCount(1, $tasks);
        $this->assertSame('Monthly maintenance', $tasks[0]->name());
    }

    /**
     * Check that given notes replace the issue's title on the entry.
     *
     * @return void
     */
    public function testUsesGivenNotes(): void
    {
        $saved = $this->service->log(
            new LogTimeRequest('bluebird-www#39', new Duration(30), $this->today, null, 'Set up nightly integrity checks'),
            $this->today
        );

        $this->assertSame('Set up nightly integrity checks', $saved->entry()->notes());
        $this->assertSame('Nightly database backups', $saved->entry()->task()->name());
    }

    /**
     * Check that an issue whose title is too long for a Zoho task is refused at the preview.
     *
     * @return void
     */
    public function testRefusesATitleTooLongForATaskAtThePreview(): void
    {
        $this->expectException(TaskNameTooLongException::class);

        $this->service->prepare(new LogTimeRequest('bluebird-www#40', new Duration(30), $this->today), $this->today);
    }

    /**
     * Check that a given task name creates the issue's task under that name, notes still from the title.
     *
     * @return void
     */
    public function testCreatesTheTaskUnderAGivenName(): void
    {
        $saved = $this->service->log(
            new LogTimeRequest('bluebird-www#40', new Duration(30), $this->today, null, null, 'Donation form updates'),
            $this->today
        );

        $this->assertTrue($saved->createsTask());
        $this->assertSame('Donation form updates', $saved->entry()->task()->name());
        $this->assertSame(
            ['Donation form updates'],
            array_map(static fn (Task $task): string => $task->name(), $this->tasks->saved)
        );
    }

    /**
     * Check that a given task name reuses the task already saved under it.
     *
     * @return void
     */
    public function testReusesTheTaskSavedUnderAGivenName(): void
    {
        $this->tasks->save(new Task(null, $this->site, 'Donation form updates'));

        $prepared = $this->service->prepare(
            new LogTimeRequest('bluebird-www#40', new Duration(30), $this->today, null, null, 'Donation form updates'),
            $this->today
        );

        $this->assertFalse($prepared->createsTask());
        $this->assertSame('t1', $prepared->entry()->task()->id());
    }

    /**
     * Check that an existing task and a new task name can't both be given.
     *
     * @return void
     */
    public function testRefusesAnExistingTaskAndATaskNameTogether(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LogTimeRequest('bluebird-www#40', new Duration(30), $this->today, 'Maintenance', null, 'Donation form');
    }

    /**
     * Check that time on a billable project, with no issue, is prepared on a new task without saving anything.
     *
     * @return void
     */
    public function testPreparesProjectTimeOnANewTask(): void
    {
        $prepared = $this->service->prepareForProject(
            new LogProjectTimeRequest('bluebird research', new Duration(80), $this->today, 'Research', 'Compared options'),
            $this->today
        );

        $this->assertNull($prepared->issue());
        $this->assertTrue($prepared->createsTask());
        $this->assertSame('Research', $prepared->entry()->task()->name());
        $this->assertSame('Bluebird Research', $prepared->entry()->task()->project()->name());
        $this->assertSame(90, $prepared->entry()->duration()->minutes());
        $this->assertSame('Compared options', $prepared->entry()->notes());
        $this->assertSame([], $this->tasks->saved);
        $this->assertSame([], $this->entries->saved);
    }

    /**
     * Check that logging project time creates the task once, then reuses it and warns about the earlier entry.
     *
     * @return void
     */
    public function testLogsProjectTimeAndReusesTheTask(): void
    {
        $request = new LogProjectTimeRequest('Bluebird Research', new Duration(30), $this->today, 'Research', 'Notes');
        $saved = $this->service->logForProject($request, $this->today);

        $this->assertSame('t1', $saved->entry()->task()->id());
        $this->assertSame('e1', $saved->entry()->id());

        $again = $this->service->prepareForProject($request, $this->today);

        $this->assertFalse($again->createsTask());
        $this->assertCount(1, $again->sameDayEntries());
        $this->assertCount(1, $this->tasks->saved);
    }

    /**
     * Check that a project not listed as billable is refused before anything is saved.
     *
     * @return void
     */
    public function testRefusesProjectTimeOnAProjectThatIsNotBillable(): void
    {
        $this->expectException(NotBillableException::class);

        try {
            $this->service->logForProject(
                new LogProjectTimeRequest('Studio Internal', new Duration(30), $this->today, 'Research', 'Notes'),
                $this->today
            );
        } finally {
            $this->assertSame([], $this->tasks->saved);
            $this->assertSame([], $this->entries->saved);
        }
    }

    /**
     * Check that a project Zoho doesn't have is reported, not created.
     *
     * @return void
     */
    public function testRefusesProjectTimeOnAnUnknownProject(): void
    {
        $this->expectException(RuntimeException::class);

        $this->service->prepareForProject(
            new LogProjectTimeRequest('Nobody', new Duration(30), $this->today, 'Research', 'Notes'),
            $this->today
        );
    }

    /**
     * Check that project time without notes is refused, since there's no issue title to fall back on.
     *
     * @return void
     */
    public function testRefusesProjectTimeWithoutNotes(): void
    {
        $this->expectException(DomainException::class);

        $this->service->prepareForProject(
            new LogProjectTimeRequest('Bluebird Research', new Duration(30), $this->today, 'Research', ' '),
            $this->today
        );
    }

    /**
     * Check that a project's tasks can be listed by the project's name.
     *
     * @return void
     */
    public function testListsAProjectsTasksByName(): void
    {
        $this->tasks->save(new Task(null, $this->research, 'Research'));

        $tasks = $this->service->tasksForProject('Bluebird Research');

        $this->assertCount(1, $tasks);
        $this->assertSame('Research', $tasks[0]->name());
    }
}
