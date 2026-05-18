<?php
header('Content-Type: text/html; charset=UTF-8');
session_start();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}


// 1. Подключение к БД
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);
try {
    $pdo = new PDO('mysql:host=localhost;dbname=u82282', 'u82282', '9786483', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    // Записываем подробности в системный лог сервера
    error_log("DB Connection Error: " . $e->getMessage());
    // Пользователю отдаем безопасный текст
    header('HTTP/1.1 500 Internal Server Error');
    die('На сервере произошла ошибка. Пожалуйста, попробуйте позже.');
}

// Вспомогательная функция для проверки прав администратора
function isAdmin($pdo) {
    if (!isset($_SERVER['PHP_AUTH_USER'])) return false;
    $stmt = $pdo->prepare("SELECT password_hash FROM admins WHERE login = ?");
    $stmt->execute([$_SERVER['PHP_AUTH_USER']]);
    $admin = $stmt->fetch();
    return $admin && password_verify($_SERVER['PHP_AUTH_PW'], $admin['password_hash']);
}

// ========== ОБРАБОТКА GET-ЗАПРОСА (Отображение формы) ==========
if ($_SERVER['REQUEST_METHOD'] == 'GET') {
    $messages = array();

    // Обработка выхода из системы
    if (isset($_GET['logout'])) {
        session_destroy();
        header('Location: index.php');
        exit();
    }

    // Проверка режима редактирования для администратора
    if (!empty($_GET['edit_id'])) {
        if (!isAdmin($pdo)) {
            header('HTTP/1.1 401 Unauthorized');
            header('WWW-Authenticate: Basic realm="Admin Page"');
            exit('У вас нет прав администратора.');
        }
        $_SESSION['admin_edit_id'] = $_GET['edit_id'];
    }

    // Вывод сообщения об успехе
    if (!empty($_COOKIE['save'])) {
        setcookie('save', '', 100000);
        $messages[] = '<div class="success">Данные успешно сохранены.</div>';
        if (!empty($_SESSION['generated_pass'])) {
            $messages[] = '<div class="success">Ваш логин: <strong>' . htmlspecialchars($_SESSION['generated_login']) . '</strong><br>' .
                          'Ваш пароль: <strong>' . htmlspecialchars($_SESSION['generated_pass']) . '</strong> (сохраните его!)</div>';
            unset($_SESSION['generated_pass']);
            unset($_SESSION['generated_login']);
        }
    }

    // Сбор ошибок из кук
    $errors = array();
    $fields = array('fio', 'phone', 'email', 'birth_date', 'gender', 'languages', 'bio', 'contract');
    foreach ($fields as $field) {
        $errors[$field] = !empty($_COOKIE[$field . '_error']);
        if ($errors[$field]) {
            setcookie($field . '_error', '', 100000);
            // Извлекаем текст и очищаем его от потенциальных тегов при получении
            $error_text = $_COOKIE[$field . '_error_msg'] ?? 'Ошибка в поле';
            $messages[] = ['type' => 'error', 'text' => $error_text];
            setcookie($field . '_error_msg', '', 100000);
        }
    }

    // Заполнение значений полей
    $values = array();
    $target_id = $_SESSION['admin_edit_id'] ?? ($_SESSION['uid'] ?? null);

    if ($target_id) {
        // Загрузка данных из БД для авторизованного пользователя или админа
        $stmt = $pdo->prepare("SELECT * FROM application WHERE id = ?");
        $stmt->execute([$target_id]);
        $row = $stmt->fetch();
        if ($row) {
            $values['fio'] = $row['fio'];
            $values['phone'] = $row['phone_number'];
            $values['email'] = $row['email'];
            $values['birth_date'] = $row['birth_date'];
            $values['gender'] = $row['sex'];
            $values['bio'] = $row['biography'];
            $values['contract'] = 1;
            
            $stmt = $pdo->prepare("SELECT l.lang_name FROM languages l JOIN record_langs rl ON l.lang_id = rl.lang_id WHERE rl.id = ?");
            $stmt->execute([$target_id]);
            $values['languages'] = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
    } else {
        // Значения из кук для неавторизованных пользователей
        foreach ($fields as $f) $values[$f] = $_COOKIE[$f.'_value'] ?? '';
        $values['languages'] = isset($_COOKIE['languages_value']) ? unserialize($_COOKIE['languages_value']) : array();
    }

    include('form.php');
} 
// ========== ОБРАБОТКА POST-ЗАПРОСА (Сохранение данных) ==========
else {
    // 1. Обработка авторизации (если нажата кнопка входа)
    if (isset($_POST['auth_submit'])) {
        $stmt = $pdo->prepare("SELECT id, pass FROM application WHERE login = ?");
        $stmt->execute([$_POST['auth_login']]);
        $user = $stmt->fetch();
        if ($user && password_verify($_POST['auth_pass'], $user['pass'])) {
            $_SESSION['uid'] = $user['id'];
            header('Location: index.php');
        } else {
            setcookie('auth_error', '1', time() + 3600);
            header('Location: index.php');
        }
        exit();
    }

    // 2. Валидация данных формы
    // ФИО
    if (empty($_POST['fio']) || !preg_match('/^[a-zA-Zа-яА-ЯёЁ\s]{1,150}$/u', $_POST['fio'])) {
        setcookie('fio_error', '1', time() + 24 * 60 * 60);
        setcookie('fio_error_msg', 'ФИО должно содержать только буквы и пробелы (1-150 символов)', time() + 24 * 60 * 60);
        $errors = TRUE;
    }
    setcookie('fio_value', $_POST['fio'] ?? '', time() + 365 * 24 * 60 * 60);
    
    // Телефон
    if (empty($_POST['phone']) || !preg_match('/^[\d\s\-\+\(\)]{10,20}$/', $_POST['phone'])) {
        setcookie('phone_error', '1', time() + 24 * 60 * 60);
        setcookie('phone_error_msg', 'Телефон должен содержать 10-20 цифр и символов + - () пробелы', time() + 24 * 60 * 60);
        $errors = TRUE;
    }
    setcookie('phone_value', $_POST['phone'] ?? '', time() + 365 * 24 * 60 * 60);
    
    // Email
    if (empty($_POST['email']) || !preg_match('/^[a-zA-Z0-9._-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', $_POST['email'])) {
        setcookie('email_error', '1', time() + 24 * 60 * 60);
        setcookie('email_error_msg', 'Введите корректный email адрес', time() + 24 * 60 * 60);
        $errors = TRUE;
    }
    setcookie('email_value', $_POST['email'] ?? '', time() + 365 * 24 * 60 * 60);
    
    // Дата рождения
    if (empty($_POST['birth_date'])) {
        setcookie('birth_date_error', '1', time() + 24 * 60 * 60);
        setcookie('birth_date_error_msg', 'Укажите дату рождения', time() + 24 * 60 * 60);
        $errors = TRUE;
    }
    setcookie('birth_date_value', $_POST['birth_date'] ?? '', time() + 365 * 24 * 60 * 60);
    
    // Пол
    if (empty($_POST['gender']) || !in_array($_POST['gender'], array('male', 'female'))) {
        setcookie('gender_error', '1', time() + 24 * 60 * 60);
        setcookie('gender_error_msg', 'Выберите пол', time() + 24 * 60 * 60);
        $errors = TRUE;
    }
    setcookie('gender_value', $_POST['gender'] ?? '', time() + 365 * 24 * 60 * 60);
    
    // Языки
    $allowed_languages = array('Pascal', 'C', 'C++', 'JavaScript', 'PHP', 'Python', 'Java', 'Haskell', 'Clojure', 'Prolog', 'Scala', 'Go');
    if (empty($_POST['languages']) || !is_array($_POST['languages'])) {
        setcookie('languages_error', '1', time() + 24 * 60 * 60);
        setcookie('languages_error_msg', 'Выберите хотя бы один язык', time() + 24 * 60 * 60);
        $errors = TRUE;
    } else {
        foreach ($_POST['languages'] as $lang) {
            if (!in_array($lang, $allowed_languages)) {
                setcookie('languages_error', '1', time() + 24 * 60 * 60);
                setcookie('languages_error_msg', 'Недопустимый язык', time() + 24 * 60 * 60);
                $errors = TRUE;
                break;
            }
        }
    }
    setcookie('languages_value', isset($_POST['languages']) ? serialize($_POST['languages']) : '', time() + 365 * 24 * 60 * 60);
    
    // Биография
    if (!empty($_POST['bio']) && strlen($_POST['bio']) > 1000) {
        setcookie('bio_error', '1', time() + 24 * 60 * 60);
        setcookie('bio_error_msg', 'Биография не более 1000 символов', time() + 24 * 60 * 60);
        $errors = TRUE;
    }
    setcookie('bio_value', $_POST['bio'] ?? '', time() + 365 * 24 * 60 * 60);
    
    // Контракт
    if (empty($_POST['contract'])) {
        setcookie('contract_error', '1', time() + 24 * 60 * 60);
        setcookie('contract_error_msg', 'Согласитесь с контрактом', time() + 24 * 60 * 60);
        $errors = TRUE;
    }
    setcookie('contract_value', $_POST['contract'] ?? '', time() + 365 * 24 * 60 * 60);

    if ($errors) {
        $query = !empty($_SESSION['admin_edit_id']) ? '?edit_id='.$_SESSION['admin_edit_id'] : '';
        header('Location: index.php' . $query);
        exit();
    }

    // 3. Сохранение/Обновление в БД
    $edit_id = $_SESSION['admin_edit_id'] ?? ($_SESSION['uid'] ?? null);

    if ($edit_id) {
        // ОБНОВЛЕНИЕ существующей записи
        $stmt = $pdo->prepare("UPDATE application SET fio=?, phone_number=?, email=?, birth_date=?, sex=?, biography=? WHERE id=?");
        $stmt->execute([$_POST['fio'], $_POST['phone'], $_POST['email'], $_POST['birth_date'], $_POST['gender'], $_POST['bio'], $edit_id]);
        
        $pdo->prepare("DELETE FROM record_langs WHERE id=?")->execute([$edit_id]);
    } else {
        // СОЗДАНИЕ новой записи
        $login = 'user' . rand(1000, 9999);
        $pass = rand(100000, 999999);
        $pass_hash = password_hash($pass, PASSWORD_DEFAULT); // Хеширование пароля
        
        $_SESSION['generated_login'] = $login;
        $_SESSION['generated_pass'] = $pass;

        $stmt = $pdo->prepare("INSERT INTO application (fio, phone_number, email, birth_date, sex, biography, login, pass) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$_POST['fio'], $_POST['phone'], $_POST['email'], $_POST['birth_date'], $_POST['gender'], $_POST['bio'], $login, $pass_hash]);
        $edit_id = $pdo->lastInsertId();
    }

    // Сохранение языков программирования
    foreach ($_POST['languages'] as $lang) {
        $l_stmt = $pdo->prepare("SELECT lang_id FROM languages WHERE lang_name = ?");
        $l_stmt->execute([$lang]);
        $l_id = $l_stmt->fetchColumn();
        $pdo->prepare("INSERT INTO record_langs (id, lang_id) VALUES (?, ?)")->execute([$edit_id, $l_id]);
    }

    // Очистка кук данных после успешного сохранения
    setcookie('save', '1');
    if (isset($_SESSION['admin_edit_id'])) {
        unset($_SESSION['admin_edit_id']);
        header('Location: admin.php');
    } else {
        header('Location: index.php');
    }
}
