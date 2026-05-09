<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

define('GEMINI_KEY', 'AIzaSyD_apVCVX8cIA0x7viiqWGmkMVNO_mGJRE');
define('DATA_DIR',   __DIR__ . '/data');
define('DATA_FILE',  DATA_DIR . '/violence_data.json');
define('LOG_FILE',   DATA_DIR . '/update_log.json');

if (!is_dir(DATA_DIR)) { mkdir(DATA_DIR, 0755, true); }

$action = strtolower(trim($_REQUEST['action'] ?? 'get'));

match ($action) {
    'get'    => handleGet(),
    'token'  => handleToken(),
    'update' => handleUpdate(),
    default  => respond(['error' => 'Ação inválida'], 400),
};

// ──────────────────────────────────────────────
function handleGet(): void {
    if (!file_exists(DATA_FILE)) {
        respond(['status' => 'no_data', 'data' => null]);
        return;
    }
    $data = json_decode(file_get_contents(DATA_FILE), true);
    respond(['status' => 'ok', 'data' => $data]);
}

function handleToken(): void {
    [$token, $exp] = makeToken();
    respond(['token' => $token, 'expires' => $exp]);
}

function handleUpdate(): void {
    $provided = trim($_REQUEST['t'] ?? '');
    [$valid]   = makeToken();

    if ($provided !== $valid) {
        respond(['error' => 'Token inválido ou expirado'], 403);
        return;
    }

    // Rate-limit: 30 min mínimo entre atualizações
    if (file_exists(DATA_FILE)) {
        $old  = json_decode(file_get_contents(DATA_FILE), true);
        $last = strtotime($old['timestamp'] ?? '2000-01-01');
        if (time() - $last < 1800) {
            respond([
                'status'  => 'rate_limited',
                'message' => 'Aguarde 30 minutos entre atualizações',
                'data'    => $old,
            ]);
            return;
        }
    }

    $result = fetchGeminiData();

    if (!$result['success']) {
        respond(['status' => 'error', 'message' => $result['error']], 502);
        return;
    }

    $data = [
        'timestamp'       => date('c'),
        'timestamp_br'    => date('d/m/Y H:i', time() - 10800), // BRT = UTC-3
        'incidents'       => $result['incidents'],
        'neighborhoods'   => $result['neighborhoods'],
        'summary'         => $result['summary'],
        'total_incidents' => count($result['incidents']),
        'sources'         => $result['sources'],
    ];

    file_put_contents(DATA_FILE, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    // Histórico de atualizações (mantém últimas 48)
    $log = file_exists(LOG_FILE)
        ? json_decode(file_get_contents(LOG_FILE), true)
        : ['updates' => []];
    $log['updates'][] = ['time' => date('c'), 'count' => count($result['incidents'])];
    if (count($log['updates']) > 48) $log['updates'] = array_slice($log['updates'], -48);
    file_put_contents(LOG_FILE, json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    respond(['status' => 'success', 'data' => $data]);
}

// ──────────────────────────────────────────────
function makeToken(): array {
    $hour  = (int)floor(time() / 3600);
    $token = substr(md5('sv_' . $hour . '_monitor_salvador'), 0, 20);
    $exp   = ($hour + 1) * 3600;
    return [$token, $exp];
}

function respond(array $payload, int $code = 200): void {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ──────────────────────────────────────────────
function fetchGeminiData(): array {
    $today = date('d/m/Y');
    $prompt = <<<PROMPT
Você é um sistema de monitoramento de violência urbana. Pesquise agora nos principais portais de notícias da Bahia e do Brasil — incluindo G1 Bahia, Correio 24horas, A Tarde, TV Bahia, Bahia Notícias, Metrópoles, R7, UOL, Band News, e redes sociais de segurança pública — por notícias sobre crimes, violência, homicídios, tiroteios, roubos, assaltos, tráfico de drogas, sequestros e outros incidentes de segurança pública que aconteceram em bairros específicos de Salvador, Bahia, Brasil nas últimas 24 a 48 horas (data de referência: $today).

Retorne EXCLUSIVAMENTE um JSON válido, sem nenhum texto antes ou depois, sem markdown, sem código de bloco. Use esta estrutura exata:

{
  "incidents": [
    {
      "neighborhood": "Nome do bairro em Salvador",
      "type": "homicidio|roubo|assalto|trafico|tiroteio|sequestro|briga|acidente|outro",
      "severity": 7,
      "datetime": "2024-01-15T14:30:00",
      "description": "Descrição objetiva do incidente em 1 a 2 frases.",
      "source": "Nome do portal"
    }
  ],
  "neighborhoods": {
    "Liberdade": 85,
    "Periperi": 72
  },
  "summary": "Resumo geral da situação de segurança em Salvador nas últimas 24h.",
  "sources": ["G1 Bahia", "Correio"]
}

Regras para o índice de bairro (0–100):
- homicidio=10, tiroteio=9, sequestro=8, trafico=7, assalto=5, roubo=4, briga=3, acidente=2
- Some os pesos de todos os incidentes por bairro; normalize para 0–100 onde 100 = bairro com pior soma acumulada.
- Inclua apenas bairros reais de Salvador, Bahia.
- Se não houver notícias relevantes em um bairro, não inclua no objeto neighborhoods.
- Foque EXCLUSIVAMENTE em Salvador, Bahia, Brasil. Ignore outros municípios.
PROMPT;

    $body = json_encode([
        'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
        'tools'    => [['google_search' => (object)[]]],
        'generationConfig' => [
            'temperature'     => 0.1,
            'maxOutputTokens' => 8192,
        ],
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=' . GEMINI_KEY,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=utf-8'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 90,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT      => 'SalvadorViolenceMonitor/2.0',
    ]);

    $raw      = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err      = curl_error($ch);
    curl_close($ch);

    if ($err)           return ['success' => false, 'error' => 'cURL: ' . $err];
    if ($httpCode !==200) return ['success' => false, 'error' => "Gemini HTTP $httpCode: " . substr($raw, 0, 300)];

    $resp = json_decode($raw, true);
    $text = $resp['candidates'][0]['content']['parts'][0]['text'] ?? '';

    // Extrai JSON mesmo se vier dentro de bloco de código markdown
    if (preg_match('/```(?:json)?\s*([\s\S]+?)\s*```/i', $text, $m)) $text = $m[1];
    elseif (preg_match('/(\{[\s\S]+\})/s', $text, $m))                $text = $m[1];

    $parsed = json_decode(trim($text), true);

    if (!is_array($parsed)) {
        return [
            'success'       => true,
            'incidents'     => [],
            'neighborhoods' => [],
            'summary'       => 'Nenhum dado estruturado retornado pela IA. Tente novamente.',
            'sources'       => [],
        ];
    }

    return [
        'success'       => true,
        'incidents'     => $parsed['incidents']     ?? [],
        'neighborhoods' => $parsed['neighborhoods'] ?? [],
        'summary'       => $parsed['summary']       ?? '',
        'sources'       => $parsed['sources']       ?? [],
    ];
}
