# События MoodDiary

## entry.created

Издатель: PHP-приложение после успешного сохранения записи. Тема: `mood-diary-dev-events`. SQS использует Raw message delivery.

```json
{
    "event_id": "entry.created:42",
    "event_type": "entry.created",
    "user_id": 1,
    "entry_id": 42
}
```

`event_id` — стабильный идентификатор события, основанный на ID записи. Повторное получение не создаёт повторное уведомление благодаря UNIQUE и ON CONFLICT DO NOTHING. `user_id` определяет получателя, `entry_id` — исходную запись. Текст дневника, email, пароли и другие личные данные не передаются.

В режиме `sync` уведомление сохраняется непосредственно приложением после искусственной задержки; в режиме `sns` приложение публикует событие. Если публикация не удалась, запись дневника сохраняется, а пользователь получает предупреждение. Transactional outbox не реализован, поэтому атомарная доставка между PostgreSQL и SNS не гарантируется.

## reminder.triggered

Издатель: служба Lambda, On-success Destination функции reminder-worker. EventBridge Scheduler асинхронно запускает функцию каждую минуту. Lambda помечает до 100 наступивших напоминаний в транзакции и возвращает список событий. SNS получает запись вызова; ниже приведены только значимые поля.

```json
{
    "responsePayload": {
        "event_type": "reminder.triggered",
        "count": 1,
        "events": [
            {
                "event_id": "reminder.triggered:42",
                "event_type": "reminder.triggered",
                "reminder_id": 42,
                "user_id": 1
            }
        ]
    }
}
```

При отсутствии напоминаний функция возвращает event_type=reminder.none, count=0, events=[]. Mailer читает responsePayload.events и ничего не делает при пустом списке. Email-подписка фильтрует тело по responsePayload.event_type=reminder.triggered. SQS-подписка получает все события с Raw message delivery.

Идентификатор напоминания стабилен, запись уведомления защищена UNIQUE(event_id). SQL использует FOR UPDATE SKIP LOCKED, чтобы параллельные вызовы не выбирали одни и те же напоминания. Время хранится в TIMESTAMPTZ, форма использует Europe/Chisinau.

Ограничение: если транзакция PostgreSQL уже зафиксирована, но доставка результата Lambda в SNS не удалась окончательно, уведомление может быть потеряно. Для гарантированного восстановления нужен transactional outbox или другой механизм повторной публикации. Статус «Обработано» означает выполнение фоновой задачи, а не гарантированную доставку письма.

