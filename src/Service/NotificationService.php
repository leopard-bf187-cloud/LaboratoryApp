<?php

use Aws\Sns\SnsClient;

final class NotificationService
{
    private PDO $pdo;
    private array $config;

    public function __construct(PDO $pdo, array $config)
    {
        $this->pdo = $pdo;
        $this->config = $config;
    }

    public function entryCreated(int $userId, int $entryId): void
    {
        $event = ['event_id' => 'entry.created:' . $entryId, 'event_type' => 'entry.created', 'user_id' => $userId, 'entry_id' => $entryId];
        $mode = $this->config['NOTIFICATION_MODE'] ?? 'sync';

        if ($mode === 'sync') {
            $delay = (int)($this->config['MAIL_DELAY_SECONDS'] ?? 3);
            sleep(max(0, $delay));
            $stmt = $this->pdo->prepare('INSERT INTO notifications (event_id, event_type, user_id, message) VALUES (:event_id, :event_type, :user_id, :message) ON CONFLICT (event_id) DO NOTHING');
            $stmt->execute(['event_id' => $event['event_id'], 'event_type' => $event['event_type'], 'user_id' => $userId, 'message' => 'Запись дневника успешно создана.']);
            return;
        }

        if ($mode !== 'sns') {
            throw new RuntimeException('Unknown notification mode');
        }

        $topic = trim((string)($this->config['SNS_TOPIC_ARN'] ?? ''));
        if ($topic === '') {
            throw new RuntimeException('SNS_TOPIC_ARN is required');
        }

        $client = new SnsClient(['version' => 'latest', 'region' => $this->config['AWS_REGION'] ?? 'eu-central-1', 'http' => ['connect_timeout' => 3, 'timeout' => 5], 'retries' => 1]);
        $client->publish(['TopicArn' => $topic, 'Message' => json_encode($event, JSON_THROW_ON_ERROR)]);
    }
}
