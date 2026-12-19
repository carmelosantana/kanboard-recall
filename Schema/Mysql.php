<?php
namespace Kanboard\Plugin\Recall\Schema;

const VERSION = 1;

function version_1(\PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS recall_cards (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INTEGER NOT NULL,
        request_key CHAR(32) NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        deck VARCHAR(60) COLLATE utf8mb4_bin NOT NULL,
        front TEXT NOT NULL,
        back TEXT NOT NULL,
        task_id INTEGER NULL,
        due_day CHAR(10) NOT NULL,
        interval_days INTEGER NOT NULL DEFAULT 0,
        ease INTEGER NOT NULL DEFAULT 2500,
        reps INTEGER NOT NULL DEFAULT 0,
        lapses INTEGER NOT NULL DEFAULT 0,
        seq INTEGER NOT NULL,
        created_day CHAR(10) NOT NULL,
        UNIQUE (user_id, request_key),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE SET NULL
    ) ENGINE=InnoDB CHARSET=utf8mb4');
    if (!has_index($pdo, 'recall_cards', 'recall_due')) {
        $pdo->exec('CREATE INDEX recall_due ON recall_cards(user_id, due_day, seq)');
    }
    if (!has_index($pdo, 'recall_cards', 'recall_task')) {
        $pdo->exec('CREATE INDEX recall_task ON recall_cards(task_id)');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS recall_reviews (
        card_id INTEGER NOT NULL,
        revision INTEGER NOT NULL,
        day CHAR(10) NOT NULL,
        grade VARCHAR(5) NOT NULL,
        prev_due CHAR(10) NOT NULL,
        prev_interval INTEGER NOT NULL,
        prev_ease INTEGER NOT NULL,
        prev_reps INTEGER NOT NULL,
        prev_lapses INTEGER NOT NULL,
        prev_seq INTEGER NOT NULL,
        PRIMARY KEY (card_id, revision),
        FOREIGN KEY (card_id) REFERENCES recall_cards(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
    if (!has_index($pdo, 'recall_reviews', 'recall_reviewed')) {
        $pdo->exec('CREATE INDEX recall_reviewed ON recall_reviews(day, card_id)');
    }
}

function has_index($pdo, string $table, string $index): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $st->execute([$table, $index]);

    return $st->fetchColumn() !== false;
}
