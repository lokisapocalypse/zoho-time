---
name: zoho-time
description: Log billable time on a GitHub issue, or on a Zoho project directly for work with no issue, to Zoho Invoice timesheets. Use when work on an issue in a billable client repo is done or the session ends, or when asked to log time, e.g. "log 3h on bluebird-www #39 today".
---

# Log time to Zoho Invoice

The `zoho-time` CLI creates a time entry, billable unless the repo is in `unbilled_repositories`, on the Zoho project for the issue's repository, on a task named by the issue's title (e.g. `Nightly database backups`), creating the task the first time. Without `--confirm` it only previews; nothing reaches Zoho.

**Clients see task names and notes on their invoices.** Nothing sent to Zoho carries the repo name, issue number or GitHub link; those appear only in the preview, for the user.

## When

- Which repos are billable is set in the CLI's config (`billable_repositories` and `billable_topics` in `~/.config/zoho-time/config.json`), and may also be spelled out in the user's own instructions. When an issue in a billable repo is done or the session ends, propose an entry.
- A repo in `unbilled_repositories` has its time logged the same way, but as not billed: the preview's `Billing:` line says `NOT billed`. That covers `log` only, so never use `log-project` or `recurring` for work that shouldn't be billed. Still propose an entry, and say it isn't billed when asking for confirmation.
- If you're not sure whether a repo is billable, run the preview: the CLI exits with code 3 ("isn't billable") for any other repo. Then say so and stop; don't propose an entry.

## Steps

1. **Estimate the time worked** from what actually happened: the session's length, `git log --since=<session start> --format='%ad %s' --date=iso` in the repo, and the issue's timestamps (`gh issue view <n> --json createdAt,closedAt,comments`). If the work went through a pull request, add a suggested time for the user's review of it (about 5 minutes for a small change, 15–30 for a medium one, more if they tested it locally or there were review rounds). Pass the unrounded total (e.g. `1h05m`); the CLI rounds up to the quarter hour.
2. **Pick the task.** Run `zoho-time tasks <repo>` to see the project's existing tasks. By default the time goes on the issue's own task (created if new). If an existing task looks like a better fit, suggest it and let the user choose; don't switch on your own. Examples: a retainer or maintenance task the work belongs to, or an earlier issue's task this one continues.

   If the issue's title is longer than 99 characters, Zoho won't take it as a task name and the preview fails with "Zoho task names can be at most 99 characters". Suggest a shorter, client-friendly name and pass it with `--task-name`; never cut the title off. Do the same when the title is fine in length but wouldn't read well on an invoice, and let the user choose. Once logged under a `--task-name`, later entries on the same issue need the same `--task-name` to land on that task (check `zoho-time tasks <repo>`).
3. **Word the notes.** They default to the issue's title. If the title is technical or internal, suggest client-friendly wording that says what was done for the client, e.g. "Back up the site's database every night and keep copies offsite" rather than "Nightly database backups with offsite copies". Plain language, no repo names, issue numbers, links or internal jargon; at most 500 characters.
4. **Preview:**
   ```
   zoho-time log <repo>#<issue> <time> [--date=YYYY-MM-DD] [--task="<existing task name or ID>" | --task-name="<new task name>"] [--notes="<client-facing text>"]
   ```
   `--task` only uses an existing task; it fails rather than creating one. `--task-name` names the issue's own task (created if new) and can't be combined with `--task`.
5. **Ask for confirmation.** Show the issue (e.g. `bluebird-www #39`), the task name (and whether it's new or existing), the Zoho project, the date, the hours, whether it's billed and the notes from the preview. Say how the hours were estimated so they can be adjusted, with the user's review time on its own line for them to confirm or correct, and mention any "Warning: this task already has … logged that day" line. Ask whether to save it.
6. **Only after a clear yes** in this conversation, run the same command with `--confirm` and report the saved entry ID. If the hours, date, task or notes are adjusted, preview again and re-confirm. A **no** means the issue isn't billed: skip it and don't ask again.

Never pass `--confirm` without that yes, even when asked to log time in the same message. A request to log time is not a confirmation of the previewed entry.

## Work without an issue

Some billable work has no GitHub issue, such as a client whose repos are on their own account, or research before there's a repo. The user's instructions say which. Log it on the Zoho project directly; the project must be listed in `billable_projects` in the config, or the CLI exits 3.

1. **Estimate the time** as above, from the session and any commits or PRs.
2. **Pick the task.** `zoho-time tasks --project="<project>"` lists the project's tasks. Use the phase or kind of work (e.g. `Research`), with a client-friendly name; a name the project doesn't have yet is created on save.
3. **Preview:** `zoho-time log-project "<project>" <time> --task="<task name or ID>" --notes="<client-facing text>" [--date=YYYY-MM-DD]`. `--task` and `--notes` are required.
4. **Confirm** as above, showing the project, task (new or existing), date, hours and notes, and save with `--confirm` only after a clear yes.

## Recurring monthly entries

Fixed blocks billed every month (hosting, maintenance, backups) are listed under `recurring` in the config, each on a task with its exact hours. They're dated the month's first day, so a month is billed as it starts, and aren't rounded.

1. **Preview:** `zoho-time recurring [--month=YYYY-MM]`. Without `--month` it takes the current month; `--month` logs an earlier one that was missed.
2. **Ask for confirmation.** Show the month, the date and each numbered entry (project, task, hours, notes, and whether it's due, already logged or can't be logged). Point out any marked "(new Zoho task)": saving creates that task on the client's project, so check its name for typos, and ask whether to save the due ones. The user may leave some out.
3. **Only after a clear yes**, run it again with `--confirm`, adding `--skip=<numbers>` for any the user left out, and report the saved entry IDs. A **no** means that month isn't logged: don't ask again.
4. **Close the month's reminder issue.** Once every due entry is saved or left out by the user, close the open "Log recurring time: <Month YYYY>" issue in `Fusani-Applications/operations` with a comment giving the count, date and total hours (`gh issue close <n> --repo Fusani-Applications/operations --comment "..."`). The yes in step 3 covers this, so say in step 2 that saving also closes the issue. Leave it open if any entry couldn't be logged.

An entry that's already in Zoho for the month is never saved twice, so running it again is safe. If an entry can't be logged (no such project), say which and how to fix it: correct the project name in the config, or create the project in Zoho Invoice.

## Other commands

- `zoho-time tasks <repo>`: tasks on the repo's Zoho project, with their IDs. `zoho-time tasks --project="<project>"` does the same for a project by name.
- `zoho-time entries [--date=YYYY-MM-DD]`: entries logged on a day.
- `zoho-time delete <entry-id>`: preview a deletion; add `--confirm` only after a yes.
- `zoho-time projects`: active Zoho projects (each repo's project is named after the repo unless mapped in the config).

## Credentials

Credentials live in the macOS Keychain (service `zoho-time`). Never ask for a client secret, grant code or token in the conversation. If the CLI says credentials are missing or rejected, ask the user to run `zoho-time auth` in their own terminal (not through `!`, which would put the answers in the conversation).
