# Changelog

## 0.2.0 — 2026-12-19

- Agents can read what is due, add and edit your cards, grade a review and undo the last grade over MCP with `recall_read` and `recall_write`. Needs McpServer 0.7.0.
- A second request that repeats installation now skips existing tables and indexes.

## 0.1.0 — 2026-12-13

- Write private question-and-answer cards in Recall or from a task's Recall panel, which opens by itself on closed tasks.
- Review due cards one at a time: Show answer, then Again, Hard, Good or Easy, each labelled with when the card returns. Space and 1–4 work on a keyboard.
- A missed card comes back later the same day, before any card you remembered.
- Undo the last grade from the review page. A double tap grades once.
- Filter the queue by deck, browse all cards with a page filter, edit with a kept draft after a conflict, and delete with confirmation.
- Task links are checked against your current project access every time they are shown.
- Read your due cards through the personal, read-only `getMyDueCards` method.
