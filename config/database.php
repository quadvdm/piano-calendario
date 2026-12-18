<?php
// config/database.php

// Las credenciales reales viven en config/credenciales.php (fuera de git).
// Si no existe, se usan variables de entorno.
$__credenciales = __DIR__ . '/credenciales.php';
if (is_file($__credenciales)) {
    require_once $__credenciales;
}
unset($__credenciales);

// Seguridad: cookie de sesión no accesible desde JavaScript, solo por HTTPS y sin envío entre sitios
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_samesite', 'Lax');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        ini_set('session.cookie_secure', '1');
    }
}

if (!defined('DB_HOST')) define('DB_HOST', getenv('DB_HOST'));
if (!defined('DB_USER')) define('DB_USER', getenv('DB_USER'));
if (!defined('DB_PASS')) define('DB_PASS', getenv('DB_PASS'));
if (!defined('DB_NAME')) define('DB_NAME', getenv('DB_NAME'));
if (!defined('ENVIRONMENT')) define('ENVIRONMENT', 'development');

class Database {
    private $conn;
    private static $instance = null;

    private function __construct() {
        $missingSettings = [];
        foreach (['DB_HOST', 'DB_USER', 'DB_PASS', 'DB_NAME'] as $setting) {
            $value = constant($setting);
            if ($value === false || ($setting !== 'DB_PASS' && $value === '')) {
                $missingSettings[] = $setting;
            }
        }
        if ($missingSettings) {
            error_log('Falta configuración de base de datos: ' . implode(', ', $missingSettings));
            die("Error de configuración del servidor.");
        }

        $this->conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        if ($this->conn->connect_error) {
            if (defined('ENVIRONMENT') && ENVIRONMENT === 'development') {
                die("<div style='padding:20px;background:#fee;border:2px solid #c33;border-radius:8px;margin:20px;'>
                    <h2 style='color:#c33;'>🚨 Error de Base de Datos</h2>
                    <p><strong>Mensaje:</strong> " . $this->conn->connect_error . "</p>
                </div>");
            } else {
                error_log("Error DB: " . $this->conn->connect_error);
                die("Error de conexión al servidor.");
            }
        }
        $this->conn->set_charset("utf8mb4");

        $this->conn->query("SET SESSION sql_mode=(SELECT REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''))");
    }

    public static function getInstance() {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    public function getConnection() { return $this->conn; }

    public function fetchAll($sql, $params = []) {
        $stmt = $this->conn->prepare($sql);
        if (!$stmt) return [];
        if (!empty($params)) {
            $types = "";
            foreach ($params as $param) {
                if (is_int($param)) $types .= "i";
                elseif (is_double($param)) $types .= "d";
                else $types .= "s";
            }
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $rows = [];
        if ($result) while ($row = $result->fetch_assoc()) $rows[] = $row;
        $stmt->close();
        return $rows;
    }

    public function query($sql, $params = []) {
        $stmt = $this->conn->prepare($sql);
        if (!$stmt) return false;
        if (!empty($params)) {
            $types = "";
            foreach ($params as $param) {
                if (is_int($param)) $types .= "i";
                elseif (is_double($param)) $types .= "d";
                else $types .= "s";
            }
            $stmt->bind_param($types, ...$params);
        }
        $success = $stmt->execute();
        $stmt->close();
        return $success;
    }
}

// --- FUNCIÓN GLOBAL DE SEGURIDAD ---
if (!function_exists('h')) {
    function h($data) {
        return htmlspecialchars((string)($data ?? ''), ENT_QUOTES, 'UTF-8');
    }
}
function enviarNotificacion($conn, $destinatario_id, $mensaje, $tipo = 'info', $link = '') {
    // 1. Capturamos silenciosamente quién está haciendo la acción
    // Si no hay sesión (ej. proceso automático), queda en NULL
    $emisor_id = $_SESSION['user_id'] ?? null;

    // 2. Insertamos en la base de datos incluyendo el emisor_id
    $sql = "INSERT INTO notificaciones (usuario_id, emisor_id, mensaje, tipo, link) VALUES (?, ?, ?, ?, ?)";
    $stmt = $conn->prepare($sql);

    // Las letras "iisss" significan: Entero, Entero, String, String, String
    $stmt->bind_param("iisss", $destinatario_id, $emisor_id, $mensaje, $tipo, $link);
    $stmt->execute();
    $stmt->close();
}
