<?php

declare(strict_types=1);

namespace ZohoTime\Domain;

/**
 * Decides which repositories' issues, and which Zoho projects without issues, time can be logged on, and
 * whether that time is billed.
 */
final class BillingPolicy
{
    /** @var list<string> */
    private readonly array $billableRepositories;

    /** @var list<string> */
    private readonly array $billableTopics;

    /** @var list<string> */
    private readonly array $billableProjects;

    /** @var list<string> */
    private readonly array $unbilledRepositories;

    /**
     * Create the policy.
     *
     * @param list<string> $billableRepositories Repositories that are always billed, e.g. ["harbor-clinic"].
     * @param list<string> $billableTopics       Repository topics that mark a client repo, e.g. ["client-bluebird"].
     * @param list<string> $billableProjects     Zoho projects that time can be logged to without an issue.
     * @param list<string> $unbilledRepositories Repositories whose time is logged as not billed, even if they're also billable.
     */
    public function __construct(
        array $billableRepositories,
        array $billableTopics,
        array $billableProjects = [],
        array $unbilledRepositories = []
    ) {
        $this->billableRepositories = array_map('strtolower', $billableRepositories);
        $this->billableTopics = array_map('strtolower', $billableTopics);
        $this->billableProjects = $billableProjects;
        $this->unbilledRepositories = array_map('strtolower', $unbilledRepositories);
    }

    /**
     * Refuse to log time without an issue on a project that isn't listed as billable.
     *
     * @param Project $project The Zoho project.
     *
     * @return void
     *
     * @throws NotBillableException When the project isn't listed.
     */
    public function assertProjectBillable(Project $project): void
    {
        if (!in_array(mb_strtolower($project->name()), array_map('mb_strtolower', $this->billableProjects), true)) {
            throw new NotBillableException(
                "\"{$project->name()}\" isn't billable without an issue: add it to billable_projects in the config"
                . ($this->billableProjects === [] ? '.' : ' (now: ' . implode(', ', $this->billableProjects) . ').')
            );
        }
    }

    /**
     * Tell whether work in a repository is billed.
     *
     * @param string       $repository The repository name.
     * @param list<string> $topics     The repository's GitHub topics.
     *
     * @return bool
     */
    public function isBillable(string $repository, array $topics): bool
    {
        if ($this->isLoggedUnbilled($repository)) {
            return false;
        }

        if (in_array(strtolower($repository), $this->billableRepositories, true)) {
            return true;
        }

        return array_intersect(array_map('strtolower', $topics), $this->billableTopics) !== [];
    }

    /**
     * Tell whether a repository's time is logged as not billed.
     *
     * @param string $repository The repository name.
     *
     * @return bool
     */
    private function isLoggedUnbilled(string $repository): bool
    {
        return in_array(strtolower($repository), $this->unbilledRepositories, true);
    }

    /**
     * Refuse to log time on an issue whose repository is neither billable nor logged as not billed.
     *
     * @param Issue        $issue  The issue to log time on.
     * @param list<string> $topics The repository's GitHub topics.
     *
     * @return void
     *
     * @throws NotBillableException When time isn't logged for the repository.
     */
    public function assertLoggable(Issue $issue, array $topics): void
    {
        if (!$this->isBillable($issue->repository(), $topics) && !$this->isLoggedUnbilled($issue->repository())) {
            throw new NotBillableException(
                "{$issue->repository()} isn't billable: only "
                . implode(', ', $this->billableRepositories)
                . ' and repos with the topic ' . implode(' or ', $this->billableTopics) . ' are billed.'
            );
        }
    }
}
