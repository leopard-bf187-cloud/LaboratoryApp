<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Core/SessionStorage.php';

SessionStorage::start();

require_once __DIR__ . '/../src/Core/Database.php';
require_once __DIR__ . '/../src/Core/CSRF.php';
require_once __DIR__ . '/../src/Core/Middleware.php';
require_once __DIR__ . '/../src/Core/Captcha.php';

require_once __DIR__ . '/../src/Repository/UserRepository.php';
require_once __DIR__ . '/../src/Repository/MoodEntryRepository.php';

require_once __DIR__ . '/../src/Validator/AuthValidator.php';
require_once __DIR__ . '/../src/Validator/MoodEntryValidator.php';

require_once __DIR__ . '/../src/Service/AuthService.php';
require_once __DIR__ . '/../src/Service/MoodEntryFormHandler.php';
require_once __DIR__ . '/../src/Repository/AttachmentRepository.php';
require_once __DIR__ . '/../src/Service/AttachmentStorage.php';
require_once __DIR__ . '/../src/Service/NotificationService.php';
require_once __DIR__ . '/../src/Repository/ReminderRepository.php';

require_once __DIR__ . '/../src/Helpers.php';

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

$pdo = Database::getConnection();

$userRepository = new UserRepository($pdo);
$entryRepository = new MoodEntryRepository($pdo);
$attachmentRepository = new AttachmentRepository($pdo);
$storageConfig = parse_ini_file(__DIR__ . '/../.env', false, INI_SCANNER_RAW);
$attachmentStorage = null;
$notificationService = new NotificationService($pdo, $storageConfig ?: []);

function getAttachmentStorage(): AttachmentStorage
{
    global $attachmentStorage, $storageConfig;
    if ($attachmentStorage === null) {
        $attachmentStorage = new AttachmentStorage((string)($storageConfig['S3_BUCKET'] ?? ''), (string)($storageConfig['AWS_REGION'] ?? ''));
    }
    return $attachmentStorage;
}

function attachUploadedFile(int $entryId, AttachmentRepository $repository): void
{
    $upload = AttachmentStorage::validateUpload($_FILES['attachment'] ?? null);
    if ($upload === null) {
        return;
    }
    $data = getAttachmentStorage()->upload($upload);
    try {
        $repository->create($entryId, $data);
    } catch (Throwable $error) {
        getAttachmentStorage()->delete($data['object_key']);
        throw $error;
    }
}


$authService = new AuthService(
    $userRepository,
    new AuthValidator()
);

$entryFormHandler = new MoodEntryFormHandler(
    new MoodEntryValidator(),
    $entryRepository
);

$loader = new FilesystemLoader(__DIR__ . '/../templates_twig');
$twig = new Environment($loader);

$twig->addFilter(new TwigFilter('energy_label', fn(string $level) => energyLabel($level)));

$page = $_GET['page'] ?? 'home';

$csrfToken = Csrf::token();
$currentUser = $authService->user();

/**
 * Выполняет редирект.
 *
 * @param string $url URL
 * @return void
 */
function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

/**
 * Проверяет POST-запрос.
 *
 * @return bool
 */
function isPost(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/**
 * Проверяет CSRF.
 *
 * @return void
 */
function requireValidCsrf(): void
{
    if (!Csrf::validate($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        echo 'Ошибка безопасности: неверный CSRF-токен.';
        exit;
    }
}

/**
 * Общие данные для шаблонов.
 *
 * @return array
 */
function baseViewData(): array
{
    return [
        'csrf_token' => Csrf::token(),
        'served_by' => gethostname() ?: 'unknown',
        'current_user' => $_SESSION['user'] ?? null,
        'is_admin' => ($_SESSION['user']['role'] ?? '') === 'admin',
    ];
}

switch ($page) {
    /*
    |--------------------------------------------------------------------------
    | Public pages
    |--------------------------------------------------------------------------
    */

    case 'home':
        echo $twig->render('home.twig', array_merge(baseViewData(), [
            'latest_entries' => $entryRepository->getLatestPublicRecords(5),
            'stats' => $entryRepository->getPublicStats(),
        ]));
        break;

    case 'login':
        echo $twig->render('auth/login.twig', array_merge(baseViewData(), [
            'errors' => [],
            'old' => [],
            'captcha_question' => Captcha::question(),
        ]));
        break;

    case 'login_store':
        if (!isPost()) {
            redirect('index.php?page=login');
        }

        requireValidCsrf();

        if (!Captcha::validate($_POST['captcha'] ?? null)) {
            echo $twig->render('auth/login.twig', array_merge(baseViewData(), [
                'errors' => ['Неверный ответ CAPTCHA.'],
                'old' => $_POST,
                'captcha_question' => Captcha::question(),
            ]));
            break;
        }

        Captcha::clear();

        $result = $authService->login($_POST);

        if ($result['success']) {
            redirect('index.php?page=list');
        }

        echo $twig->render('auth/login.twig', array_merge(baseViewData(), [
            'errors' => $result['errors'],
            'old' => $_POST,
        ]));
        break;

    case 'register':
        echo $twig->render('auth/register.twig', array_merge(baseViewData(), [
            'errors' => [],
            'old' => [],
            'action' => 'index.php?page=register_store',
            'title' => 'Регистрация',
            'captcha_question' => Captcha::question(),
        ]));
        break;

    case 'register_store':
        if (!isPost()) {
            redirect('index.php?page=register');
        }

        requireValidCsrf();

        if (!Captcha::validate($_POST['captcha'] ?? null)) {
            echo $twig->render('auth/register.twig', array_merge(baseViewData(), [
                'errors' => ['Неверный ответ CAPTCHA.'],
                'old' => $_POST,
                'action' => 'index.php?page=register_store',
                'title' => 'Регистрация',
                'captcha_question' => Captcha::question(),
            ]));
            break;
        }
            
        Captcha::clear();

        $result = $authService->register($_POST);

        if ($result['success']) {
            redirect('index.php?page=login');
        }

        echo $twig->render('auth/register.twig', array_merge(baseViewData(), [
            'errors' => $result['errors'],
            'old' => $_POST,
            'action' => 'index.php?page=register_store',
            'title' => 'Регистрация',
        ]));
        break;

    case 'logout':
        $authService->logout();
        redirect('index.php?page=home');
        break;

    /*
    |--------------------------------------------------------------------------
    | Mood diary protected pages
    |--------------------------------------------------------------------------
    */

    case 'list':
        Middleware::requireAuth();

        $sortField = $_GET['sort'] ?? 'created_at';
        $order = $_GET['order'] ?? 'desc';
        $query = trim($_GET['q'] ?? '');

        if (Middleware::isAdmin()) {
            $entries = $query !== ''
                ? $entryRepository->searchAllRecords($query)
                : $entryRepository->getAllRecords($sortField, $order);
        } else {
            $entries = $query !== ''
                ? $entryRepository->searchRecordsByUserId(Middleware::userId(), $query)
                : $entryRepository->getRecordsByUserId(Middleware::userId(), $sortField, $order);
        }

        $notificationWarning = $_SESSION['notification_warning'] ?? '';
        unset($_SESSION['notification_warning']);
        echo $twig->render('entries/list.twig', array_merge(baseViewData(), [
            'notification_warning' => $notificationWarning,
            'entries' => $entries,
            'attachments_by_entry' => $attachmentRepository->findByEntryIds($entries),
            'sort' => $sortField,
            'order' => $order,
            'query' => $query,
        ]));
        break;

    case 'reminders':
        Middleware::requireAuth();
        $repository = new ReminderRepository($pdo);
        $zone = new DateTimeZone('Europe/Chisinau');
        $error = $_SESSION['reminder_error'] ?? '';
        unset($_SESSION['reminder_error']);
        echo $twig->render('reminders.twig', array_merge(baseViewData(), ['reminders' => $repository->listByUser(Middleware::userId()), 'default_time' => (new DateTimeImmutable('+4 minutes', $zone))->format('Y-m-d\\TH:i'), 'error' => $error]));
        break;

    case 'reminder_store':
        Middleware::requireAuth();
        if (!isPost()) {
            redirect('index.php?page=reminders');
        }
        requireValidCsrf();
        $zone = new DateTimeZone('Europe/Chisinau');
        $value = $_POST['remind_at'] ?? '';
        $when = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $value, $zone) : false;
        if (!$when || $when->format('Y-m-d\\TH:i') !== $value || $when <= new DateTimeImmutable('now', $zone)) {
            $_SESSION['reminder_error'] = 'Укажите корректную дату и время в будущем.';
            redirect('index.php?page=reminders');
        }
        $repository = new ReminderRepository($pdo);
        $repository->create(Middleware::userId(), $when);
        redirect('index.php?page=reminders');
        break;

    case 'notifications':
        Middleware::requireAuth();
        $stmt = $pdo->prepare('SELECT event_type, message, created_at FROM notifications WHERE user_id = :user_id ORDER BY created_at DESC, id DESC LIMIT 100');
        $stmt->execute(['user_id' => Middleware::userId()]);
        echo $twig->render('notifications.twig', array_merge(baseViewData(), ['notifications' => $stmt->fetchAll()]));
        break;

    case 'create':
        Middleware::requireAuth();

        echo $twig->render('entries/form.twig', array_merge(baseViewData(), [
            'mode' => 'create',
            'action' => 'index.php?page=store',
            'entry' => null,
            'moods' => $entryRepository->getAllMoods(),
            'errors' => [],
        ]));
        break;

    case 'store':
        Middleware::requireAuth();

        if (!isPost()) {
            redirect('index.php?page=create');
        }

        requireValidCsrf();

        $result = $entryFormHandler->create(Middleware::userId(), $_POST);

        if ($result['success']) {
            try {
                $notificationService->entryCreated(Middleware::userId(), (int)$result['id']);
            } catch (Throwable $error) {
                error_log('Notification dispatch failed for entry ' . (int)$result['id'] . ': ' . get_class($error));
                $_SESSION['notification_warning'] = 'Запись сохранена, но отправить уведомление не удалось.';
            }
            try {
                attachUploadedFile((int)$result['id'], $attachmentRepository);
            } catch (Throwable $error) {
                error_log((string)$error);
                echo $twig->render('entries/form.twig', array_merge(baseViewData(), ['mode' => 'edit', 'action' => 'index.php?page=update&id=' . $result['id'], 'entry' => $_POST, 'attachments' => [], 'moods' => $entryRepository->getAllMoods(), 'errors' => ['Запись сохранена, но вложение загрузить не удалось. Повторите загрузку при редактировании записи.']]));
                break;
            }
            redirect('index.php?page=list');
        }

        echo $twig->render('entries/form.twig', array_merge(baseViewData(), [
            'mode' => 'create',
            'action' => 'index.php?page=store',
            'entry' => $_POST,
            'moods' => $entryRepository->getAllMoods(),
            'errors' => $result['errors'],
        ]));
        break;

    case 'edit':
        Middleware::requireAuth();

        $id = (int)($_GET['id'] ?? 0);

        $entry = Middleware::isAdmin()
            ? $entryRepository->getRecordById($id)
            : $entryRepository->getRecordByIdAndUserId($id, Middleware::userId());

        if (!$entry) {
            http_response_code(404);
            echo $twig->render('error.twig', array_merge(baseViewData(), [
                'message' => 'Запись не найдена или доступ запрещён.',
            ]));
            break;
        }

        echo $twig->render('entries/form.twig', array_merge(baseViewData(), [
            'mode' => 'edit',
            'action' => 'index.php?page=update&id=' . $id,
            'entry' => $entry,
            'attachments' => $attachmentRepository->findByEntryId($id),
            'moods' => $entryRepository->getAllMoods(),
            'errors' => [],
        ]));
        break;

    case 'attachment_download':
        Middleware::requireAuth();
        $attachment = $attachmentRepository->findAccessible((int)($_GET['id'] ?? 0), Middleware::userId(), Middleware::isAdmin());
        if (!$attachment) {
            http_response_code(404);
            echo 'Вложение не найдено.';
            break;
        }
        header('Location: ' . getAttachmentStorage()->createDownloadUrl($attachment), true, 302);
        exit;

    case 'attachment_delete':
        Middleware::requireAuth();
        if (!isPost()) {
            http_response_code(405);
            break;
        }
        requireValidCsrf();
        $attachment = $attachmentRepository->findAccessible((int)($_POST['id'] ?? 0), Middleware::userId(), Middleware::isAdmin());
        if ($attachment) {
            getAttachmentStorage()->delete($attachment['object_key']);
            $attachmentRepository->delete((int)$attachment['id']);
        }
        redirect('index.php?page=edit&id=' . (int)($attachment['entry_id'] ?? 0));
        break;

    case 'update':
        Middleware::requireAuth();

        if (!isPost()) {
            redirect('index.php?page=list');
        }

        requireValidCsrf();

        $id = (int)($_GET['id'] ?? 0);

        $result = $entryFormHandler->update(
            $id,
            Middleware::userId(),
            Middleware::isAdmin(),
            $_POST
        );

        if ($result['success']) {
            try {
                attachUploadedFile($id, $attachmentRepository);
            } catch (Throwable $error) {
                error_log((string)$error);
                echo $twig->render('entries/form.twig', array_merge(baseViewData(), ['mode' => 'edit', 'action' => 'index.php?page=update&id=' . $id, 'entry' => $_POST, 'attachments' => $attachmentRepository->findByEntryId($id), 'moods' => $entryRepository->getAllMoods(), 'errors' => ['Изменения сохранены, но вложение загрузить не удалось.']]));
                break;
            }
            redirect('index.php?page=list');
        }

        echo $twig->render('entries/form.twig', array_merge(baseViewData(), [
            'mode' => 'edit',
            'action' => 'index.php?page=update&id=' . $id,
            'entry' => array_merge($_POST, ['id' => $id]),
            'moods' => $entryRepository->getAllMoods(),
            'errors' => $result['errors'],
        ]));
        break;

    case 'delete':
        Middleware::requireAuth();

        if (!isPost()) {
            redirect('index.php?page=list');
        }

        requireValidCsrf();

        $id = (int)($_POST['id'] ?? 0);

        if ($id > 0) {
            $entry = Middleware::isAdmin() ? $entryRepository->getRecordById($id) : $entryRepository->getRecordByIdAndUserId($id, Middleware::userId());
            if ($entry) {
                $attachments = $attachmentRepository->findByEntryId($id);
                foreach ($attachments as $attachment) {
                    getAttachmentStorage()->delete($attachment['object_key']);
                }
                if (Middleware::isAdmin()) {
                    $entryRepository->deleteRecord($id);
                } else {
                    $entryRepository->deleteRecordByUserId($id, Middleware::userId());
                }
            }
        }

        redirect('index.php?page=list');
        break;

    /*
    |--------------------------------------------------------------------------
    | Admin pages
    |--------------------------------------------------------------------------
    */

    case 'admin_users':
        Middleware::requireAdmin();

        echo $twig->render('admin/users.twig', array_merge(baseViewData(), [
            'users' => $userRepository->findAll(),
        ]));
        break;

    case 'admin_create_user':
        Middleware::requireAdmin();

        echo $twig->render('auth/register.twig', array_merge(baseViewData(), [
            'errors' => [],
            'old' => [],
            'action' => 'index.php?page=admin_store_user',
            'title' => 'Создание администратора',
        ]));
        break;

    case 'admin_store_user':
        Middleware::requireAdmin();

        if (!isPost()) {
            redirect('index.php?page=admin_create_user');
        }

        requireValidCsrf();

        $result = $authService->createAdmin($_POST);

        if ($result['success']) {
            redirect('index.php?page=admin_users');
        }

        echo $twig->render('auth/register.twig', array_merge(baseViewData(), [
            'errors' => $result['errors'],
            'old' => $_POST,
            'action' => 'index.php?page=admin_store_user',
            'title' => 'Создание администратора',
        ]));
        break;

    case 'admin_entries':
        Middleware::requireAdmin();

        $sortField = $_GET['sort'] ?? 'created_at';
        $order = $_GET['order'] ?? 'desc';
        $query = trim($_GET['q'] ?? '');

        $entries = $query !== ''
            ? $entryRepository->searchAllRecords($query)
            : $entryRepository->getAllRecords($sortField, $order);

        echo $twig->render('entries/list.twig', array_merge(baseViewData(), [
            'entries' => $entries,
            'sort' => $sortField,
            'order' => $order,
            'query' => $query,
        ]));
        break;

    case 'admin_delete_user':
        Middleware::requireAdmin();

        if (!isPost()) {
            redirect('index.php?page=admin_users');
        }

        requireValidCsrf();

        $id = (int)($_POST['id'] ?? 0);

        if ($id > 0 && $id !== Middleware::userId()) {
            $userRepository->deleteById($id);
        }

        redirect('index.php?page=admin_users');
        break;

    /*
    |--------------------------------------------------------------------------
    | Fallback
    |--------------------------------------------------------------------------
    */

    default:
        http_response_code(404);
        echo $twig->render('error.twig', array_merge(baseViewData(), [
            'message' => 'Страница не найдена.',
        ]));
        break;
}


