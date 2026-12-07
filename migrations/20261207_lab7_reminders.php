<?php

return [
    'up' => static function (PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS reminders (
            id BIGSERIAL PRIMARY KEY,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            remind_at TIMESTAMPTZ NOT NULL,
            triggered_at TIMESTAMPTZ,
            created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_reminders_due ON reminders (remind_at, id) WHERE triggered_at IS NULL');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_reminders_user ON reminders (user_id, remind_at DESC)');
    },
];
