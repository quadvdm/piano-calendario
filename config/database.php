<?php
// config/database.php

// Las credenciales reales viven en config/credenciales.php (fuera de git).
// Si no existe, se usan variables de entorno.
$__credenciales = __DIR__ . '/credenciales.php';
if (is_file($__credenciales)) {
    require_once $__credenciales;
}
unset($__credenciales);

// ---------------------------------------------------------------
// Seguridad: protección contra pedidos falsificados desde otros sitios (CSRF)
// Usa las cabeceras que envía el navegador (Sec-Fetch-Site / Origin / Referer):
// los pedidos que vienen de páginas de este mismo sitio pasan sin cambios.
// ---------------------------------------------------------------
if (!function_exists('pedido_de_otro_sitio')) {
    function host_actual(): string {
        return strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    }
    function mismo_host(string $url): bool {
        $h = strtolower((string)parse_url($url, PHP_URL_HOST));
        return $h !== '' && $h === host_actual();
    }
    /** true si el navegador indica que el pedido viene de OTRO sitio web. */
    function pedido_de_otro_sitio(): bool {
        $sitio = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
        if ($sitio !== '') return $sitio === 'cross-site';
        $origen = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origen !== '' && $origen !== 'null') return !mismo_host($origen);
        $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
        if ($ref !== '') return !mismo_host($ref);
        return false;
    }
    /** Para acciones por enlace (borrar, restaurar, trasladar...): exige que vengan del propio sitio. */
    function exigir_mismo_origen(): void {
        $sitio = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
        $ok = $sitio !== ''
            ? in_array($sitio, ['same-origin', 'same-site', 'none'], true)
            : mismo_host((string)($_SERVER['HTTP_REFERER'] ?? ''));
        if (!$ok) {
            http_response_code(403);
            header('Content-Type: text/html; charset=UTF-8');
            exit('<p style="font-family:Arial;padding:30px">Por seguridad, esta acción solo puede hacerse desde el panel del sitio. <a href="javascript:history.back()">Volver</a></p>');
        }
    }
}
// Todo formulario POST que llegue desde otro sitio se rechaza.
if (PHP_SAPI !== 'cli' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && pedido_de_otro_sitio()) {
    http_response_code(403);
    exit('Solicitud rechazada por seguridad.');
}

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
