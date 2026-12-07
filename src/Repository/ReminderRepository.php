<?php

final class ReminderRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function create(int $userId, DateTimeImmutable $remindAt): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO reminders (user_id, remind_at) VALUES (:user_id, :remind_at)');
        $stmt->execute(['user_id' => $userId, 'remind_at' => $remindAt->format(DateTimeInterface::ATOM)]);
    }

    public function listByUser(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, remind_at, triggered_at FROM reminders WHERE user_id = :user_id ORDER BY remind_at DESC, id DESC LIMIT 100');
        $stmt->execute(['user_id' => $userId]);
        return $stmt->fetchAll();
    }
}
