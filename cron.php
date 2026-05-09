<?php
/**
 * CRON JOB — Monitor de Violência Salvador
 *
 * Configurar no cPanel > Cron Jobs:
 *   A cada hora: 0 * * * * /usr/bin/php /home/SEU_USUARIO/public_html/cron.php >> /dev/null 2>&1
 *   A cada 30min: 0,30 * * * * /usr/bin/php /home/SEU_USUARIO/public_html/cron.php >> /dev/null 2>&1
 *
 * Também pode ser chamado via URL (protegido por token):
 *   https://seusite.com/cron.php?k=CHAVE_CRON
 */

define('CRON_KEY', 'sv_cron_2024_salvador');

// Se chamado via HTTP, valida chave
if (php_sapi_name() !== 'cli') {
    $k = $_GET['k'] ?? '';
    if ($k !== CRON_KEY) {
        http_response_code(403);
        die('Acesso negado.');
    }
}

// Reutiliza a lógica do proxy.php
$_REQUEST['action'] = 'update';

// Gera o token válido atual
$hour  = (int)floor(time() / 3600);
$token = substr(md5('sv_' . $hour . '_monitor_salvador'), 0, 20);
$_REQUEST['t'] = $token;

echo "[".date('d/m/Y H:i')."] Iniciando atualização automática...\n";

ob_start();
require __DIR__ . '/proxy.php';
$output = ob_get_clean();

$result = json_decode($output, true);
if ($result && $result['status'] === 'success') {
    echo "[".date('d/m/Y H:i')."] Sucesso: ".($result['data']['total_incidents'] ?? 0)." incidentes registrados.\n";
} elseif ($result && $result['status'] === 'rate_limited') {
    echo "[".date('d/m/Y H:i')."] Rate limited: ".$result['message']."\n";
} else {
    echo "[".date('d/m/Y H:i')."] Erro: ".($result['message'] ?? $output)."\n";
}
