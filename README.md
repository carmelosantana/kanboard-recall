# Recall

Recall turns what a finished task taught you into private flashcards for Kanboard, then brings each card back just before you would forget it. Open **Recall** from the account menu, the Harbor launcher or the Switchboard palette.

## Install

Use Kanboard 1.2.47 or later with PHP 8.4 or later. Extract the ZIP into the Kanboard plugins directory so the entry point is `plugins/Recall/Plugin.php`. Kanboard creates two tables on first load. SQLite, MariaDB and PostgreSQL are supported. Harbor 2.8 and Switchboard 1.4 are optional. There is no build step or external service.

## Write cards

- **From a task.** Open a task you can view. A Recall panel sits above the description and is already open once the task is closed: write a question, its answer and an optional deck, then choose **Save card**. You return to the task, which now links to your cards from it.
- **In Recall.** Choose **Add card** on the review page.

Line breaks are kept. Questions and answers hold up to 4000 characters, deck names up to 60. A blank deck becomes **General**. A new card is due the day you write it.

## Review

The review page shows one card at a time, overdue cards first. Choose **Show answer**, then grade how well you remembered it. Each button shows when the card would come back.

| Grade | A new or just-missed card | A card with an interval of n days |
|---|---|---|
| Again | later today | later today |
| Hard | in 1 day | in at least n + 1 days (n × 1.2) |
| Good | in 3 days | in at least n + 1 days (n × ease) |
| Easy | in 1 week | in at least n + 1 days (n × ease × 1.3) |

Ease starts at 2.5, drops on Hard (−0.15) and on Again once the card has an interval (−0.2), rises on Easy (+0.15) and stays between 1.3 and 3.5. Intervals stop at a year. A missed card goes behind the other cards due today, so it comes back before anything you remembered. On a keyboard, Space shows the answer and 1–4 grade it.

After a grade, **Undo** puts the card back in front of you with its previous schedule. Deck chips narrow the queue. **All cards** lists every card, newest first, 50 per page, with a filter for the page; open one to edit its text or deck, or delete it.

Days follow your Kanboard time zone, with the instance zone as fallback.

## Privacy and removal

Cards are private to the account that wrote them. Nobody else can list, open, review, edit or delete them through Recall or its API, including project managers and application administrators. The data is stored in the Kanboard database and its backups; protect both accordingly.

A card can point at one task. Recall checks that you can still view the task's project each time it shows the link. If you lose access, or the task moves to a project you cannot view, the card keeps its text and shows "Linked task unavailable". Recall never changes tasks and never notifies anyone.

Deleting a card deletes its review history. Deleting your account deletes your cards. Disabling it keeps them hidden. Deleting a task or its project clears the link and keeps the card. A repeated submit never creates a second card or grades twice, and a form left open after the card changed elsewhere saves nothing; an edit keeps what you typed so one more click saves it.

## Data for agents

Use a personal JSON-RPC token. Application-wide tokens and disabled accounts are denied. There are no write methods.

| Method | Parameters | Returned | Excluded |
|---|---|---|---|
| `getMyDueCards` | Optional nonnegative integer `offset` (default 0) and optional exact `deck` name (blank means every deck) | Up to 50 of your cards due today or earlier, in review order (due day, queue position, id). Each row has `id`, `deck`, `front`, `back`, `due_day` (YYYY-MM-DD), `interval_days` and `task` (`{id, title}` while you can view the task's project, otherwise `null`). | Other users' cards, cards not yet due, ease, review counts, review history, form keys and credentials |

## MCP tools

With the [McpServer](https://github.com/carmelosantana/kanboard-mcp-server) plugin 0.7.0 or later, an agent can write cards from finished work and quiz you in chat. Without it nothing changes.

| Tool | Actions | Who |
|---|---|---|
| `recall_read` | `due`, `list`, `get` | Any active account, for its own cards. Read-only tokens may call it. |
| `recall_write` | `add`, `update`, `grade`, `undo_grade` | The card's owner |

- Cards are private to the account behind the token. To use your cards with an agent, create a token on your own account. An agent account sees only its own cards, and `account` in each list says whose they are.
- `update`, `grade` and `undo_grade` need the `revision` of the last read or write. Repeating a grade with the same revision counts once.
- `preview` in `get` is the number of days each grade would give.
- `undo_grade` takes back the last grade only, before any other change to the card.
- Lists cut a question or answer over 300 characters and say `truncated: true`. `get` returns it whole.
- Cards are deleted in Recall only.

## Development

From the Kanboard plugin harness, run `testing/run-plugin-tests.sh Recall`, then `testing/run-realdb-tests.sh Recall mariadb` and `testing/run-realdb-tests.sh Recall postgres`. The harness also holds the disposable browser scenario in `scripts/e2e/recall/run.mjs`.
