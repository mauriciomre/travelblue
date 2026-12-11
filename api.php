<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

require_once __DIR__ . '/db.php';

define('ADMIN_USER', 'admin');
define('ADMIN_PASS', 'travelblue2025');

function checkAuth($data) {
    if (!isAdminAuth($data)) {
        http_response_code(401);
        die(json_encode(['error' => 'No autorizado']));
    }
}

// Variante de checkAuth() que no corta la ejecución — usada para decidir qué
// devolver (ej. productos con mostrar=0) en vez de exigir login.
function isAdminAuth($data) {
    global $db;
    $u = $data['_user'] ?? '';
    $p = $data['_pass'] ?? '';
    if ($u === '' || $p === '') return false;
    $r = $db->query("SELECT valor FROM config WHERE clave='admin_pass' LIMIT 1");
    $row = $r ? $r->fetch_assoc() : null;
    $validPass = $row ? $row['valor'] : ADMIN_PASS;
    return $u === ADMIN_USER && hash_equals($validPass, $p);
}

// Interpreta el valor de una celda de Excel para el campo MOSTRAR (booleano) —
// mismo criterio permisivo que ya usa el proyecto hermano (cindy_preventa) para INGRESO.
function parse_mostrar_valor($v) {
    $v = strtoupper(trim(strval($v)));
    return in_array($v, ['SI', 'SÍ', 'S', 'YES', 'Y', '1', 'TRUE', 'X'], true) ? 1 : 0;
}

// El campo "foto" queda NULL en muchísimos productos reales (los que entraron
// por Excel o por Manager nunca lo tocan) aunque el archivo exista de verdad
// en imgs/<codigo>.jpeg (subido por otra vía) — mismo fallback que ya usa
// getImgUrl() en el frontend para decidir qué mostrar. Esta función replica
// ese mismo criterio para poder filtrar "con/sin foto" contra la realidad,
// no solo contra el campo de la base.
function producto_tiene_foto($codigo, $foto) {
    if (!empty($foto)) return true;
    $guessPath = __DIR__ . '/imgs/' . str_replace('/', '_', $codigo) . '.jpeg';
    return file_exists($guessPath);
}

// ── Sync con Manager2Max ─────────────────────────────────────────────────────
// Reglas de negocio confirmadas por Mauricio (Mi-Cerebro/proyectos/travelblue-catalogo-backlog.md):
define('MANAGER_MARCAS', ['TRAVEL BLUE', 'ANOMEO', 'SLOOTH']);
define('MANAGER_LISTA_MAYORISTA', 11); // "Travel Blue S"
define('MANAGER_LISTA_PVP', 1);        // "Público General" (Mauricio dijo "Público" — es la única lista con ese nombre base)
// Mobiliario de punto de venta / conceptos de facturación: no son artículos para vender, nunca entran al catálogo
// (mismo criterio que ya usa el sync minorista, WOO_RUBROS_EXCLUIDOS) — decidido el 21/11/2026.
define('MAYORISTA_RUBROS_EXCLUIDOS', ['EXHIBIDORES', 'CONCEPTOS']);

// ── Fuente del sync: Odoo (por defecto) o Manager ───────────────────────────
// Manager se va a dejar de usar (decisión de Mauricio 04/11/2026): el catálogo
// pasa a leer de Odoo, que ya recibe todo de Manager cada 5 min. Las credenciales
// van en db.php (ODOO_BASE_URL / ODOO_API_KEY), nunca en el repo; en Docker
// local llegan por variables de entorno.
if (!defined('ODOO_BASE_URL')) define('ODOO_BASE_URL', getenv('ODOO_BASE_URL') ?: '');
if (!defined('ODOO_API_KEY'))  define('ODOO_API_KEY',  getenv('ODOO_API_KEY')  ?: '');
// Listas de precios de Odoo (verificado 21/11/2026 contra los 200 productos del catálogo, 200/200):
//  - precio mayorista = lista 10 "Travel Blue" (con IVA incluido). La 11 "Travel Blue S" es la misma sin IVA.
//  - PVP = lista 5 "Predeterminado" (Público General, SIN IVA) x 1,21 — así lo mostraba el catálogo con Manager.
define('ODOO_LISTA_MAYORISTA', 10);
define('ODOO_LISTA_MAYORISTA_SIN_IVA', 11);
define('ODOO_LISTA_PVP', 5);
define('ODOO_IVA', 1.21);

// ── Avisos por WhatsApp (Ultramsg) ─────────────────────────────────────────
// Mismo proveedor, instancia y destinatario que la sync Manager→Odoo (integracion-manager-odoo/
// notificaciones.py). Credenciales en db.php (ULTRAMSG_INSTANCE / ULTRAMSG_TOKEN / ULTRAMSG_TO), nunca
// en el repo. Misma política de avisos: UNO al empezar la falla, un recordatorio cada 30 min si sigue
// igual, uno nuevo si cambia la causa y UN "recuperado" cuando vuelve a andar (no un mensaje por corrida).
if (!defined('ULTRAMSG_INSTANCE')) define('ULTRAMSG_INSTANCE', getenv('ULTRAMSG_INSTANCE') ?: '');
if (!defined('ULTRAMSG_TOKEN'))    define('ULTRAMSG_TOKEN',    getenv('ULTRAMSG_TOKEN')    ?: '');
if (!defined('ULTRAMSG_TO'))       define('ULTRAMSG_TO',       getenv('ULTRAMSG_TO')       ?: '');
if (!defined('ULTRAMSG_BASE'))     define('ULTRAMSG_BASE',     getenv('ULTRAMSG_BASE')     ?: 'https://api.ultramsg.com');
define('ALERTA_RECORDAR_MIN', 30);

// Destinatario: el que se carga en Configuración → Sincronización (config.wa_destino); si no hay, el de db.php.
function wa_destino() {
    global $db;
    $r = $db ? $db->query("SELECT valor FROM config WHERE clave='wa_destino'") : null;
    $row = $r ? $r->fetch_assoc() : null;
    return ($row && $row['valor'] !== '') ? $row['valor'] : ULTRAMSG_TO;
}

function wa_credenciales() {
    return ULTRAMSG_INSTANCE !== '' && ULTRAMSG_TOKEN !== '';
}

function wa_configurado() {
    return wa_credenciales() && wa_destino() !== '';
}

// Fire-and-forget: devuelve false (sin excepción) si no se pudo enviar.
function wa_notificar($texto) {
    if (!wa_configurado()) return false;
    $ch = curl_init(rtrim(ULTRAMSG_BASE, '/') . '/' . ULTRAMSG_INSTANCE . '/messages/chat');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['token' => ULTRAMSG_TOKEN, 'to' => wa_destino(), 'body' => $texto], JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($err || $code < 200 || $code >= 300) return false;
    $d = json_decode($resp, true);
    return !(is_array($d) && !empty($d['error']));
}

function alerta_estado($db, $k) {
    $c = 'alerta_' . $k;
    $st = $db->prepare("SELECT valor FROM config WHERE clave=?");
    $st->bind_param('s', $c);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $d = $r ? json_decode($r['valor'], true) : null;
    return is_array($d) ? $d : null;
}

function alerta_guardar($db, $k, $estado) {
    $c = 'alerta_' . $k;
    if ($estado === null) {
        $st = $db->prepare("DELETE FROM config WHERE clave=?");
        $st->bind_param('s', $c);
    } else {
        $v = json_encode($estado);
        $st = $db->prepare("INSERT INTO config (clave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor=?");
        $st->bind_param('sss', $c, $v, $v);
    }
    $st->execute();
}

// "Misma causa" para no repetir avisos: el texto sin números (horas, códigos, cantidades).
function alerta_firma($texto) {
    return substr(trim(preg_replace('/\d+/', '#', (string)$texto)), 0, 60);
}

// Avisa una falla de $origen ('mayorista' | 'minorista' | 'clave_odoo'). Nunca tira abajo al que llama.
function alerta_falla($db, $origen, $titulo, $detalle, $recordarMin = ALERTA_RECORDAR_MIN) {
    try {
        $ahora = time();
        $detalle = substr(trim((string)$detalle), 0, 300);
        $firma = alerta_firma($detalle);
        $est = alerta_estado($db, $origen);
        $accion = null;
        if ($est === null) {
            $accion = 'nuevo';
            $nuevo = ['desde' => $ahora, 'firma' => $firma, 'ultimo' => $ahora, 'fallas' => 1];
        } else {
            $nuevo = $est;
            $nuevo['fallas'] = ($est['fallas'] ?? 1) + 1;
            if (($est['firma'] ?? '') !== $firma) { $accion = 'nuevo'; $nuevo['firma'] = $firma; $nuevo['ultimo'] = $ahora; }
            elseif ($ahora - ($est['ultimo'] ?? 0) >= $recordarMin * 60) { $accion = 'recordar'; $nuevo['ultimo'] = $ahora; }
        }
        if ($accion === null) { alerta_guardar($db, $origen, $nuevo); return; }
        if ($accion === 'recordar') {
            $min = intval(($ahora - $nuevo['desde']) / 60);
            $txt = "⚠️ Catálogo Travel Blue — $titulo sigue fallando hace $min min ({$nuevo['fallas']} corridas seguidas).\n$detalle";
        } else {
            $cada = $recordarMin >= 60 ? intval($recordarMin / 60) . ' h' : "$recordarMin min";
            $txt = "⚠️ Catálogo Travel Blue — $titulo falló\n$detalle\nSolo se vuelve a avisar cada $cada si sigue igual, o cuando se recupere.";
        }
        if (wa_notificar($txt)) alerta_guardar($db, $origen, $nuevo);
        elseif ($est !== null) { $est['fallas'] = $nuevo['fallas']; alerta_guardar($db, $origen, $est); } // reintenta el aviso en la próxima corrida
    } catch (Throwable $e) { /* un fallo del aviso nunca tapa el error real */ }
}

// Corrida OK: si había una falla avisada, manda UN "recuperado" y la da por cerrada.
function alerta_recuperacion($db, $origen, $titulo) {
    try {
        $est = alerta_estado($db, $origen);
        if ($est === null) return;
        $min = intval((time() - ($est['desde'] ?? time())) / 60);
        if (wa_notificar("✅ Catálogo Travel Blue — $titulo recuperado: estuvo con falla ~$min min ({$est['fallas']} corridas). Retoma solo.")) {
            alerta_guardar($db, $origen, null);
        }
    } catch (Throwable $e) { }
}

// Historial de lo que cambió cada sync (se ve en Configuración → Sincronización).
function sync_fmt_num($v) {
    $v = floatval($v);
    return '$' . (abs($v - round($v)) < 0.005 ? number_format($v, 0, ',', '.') : number_format($v, 2, ',', '.'));
}

function sync_registrar_cambio($db, $runId, $origen, $codigo, $descripcion, $accion, $detalle) {
    try {
        $d = mb_substr((string)$descripcion, 0, 250);
        $t = mb_substr((string)$detalle, 0, 490);
        $st = $db->prepare("INSERT INTO sync_cambios (run_id, origen, codigo, descripcion, accion, detalle) VALUES (?,?,?,?,?,?)");
        $st->bind_param('ssssss', $runId, $origen, $codigo, $d, $accion, $t);
        $st->execute();
    } catch (Throwable $e) { }
}

function sync_detalle_mayorista($ant, $it) {
    $p = [];
    if (abs(floatval($ant['precio_mayorista']) - floatval($it['precio_mayorista'])) >= 0.05) $p[] = 'mayorista ' . sync_fmt_num($ant['precio_mayorista']) . ' → ' . sync_fmt_num($it['precio_mayorista']);
    if (abs(floatval($ant['pvp']) - floatval($it['pvp'])) >= 0.05) $p[] = 'PVP ' . sync_fmt_num($ant['pvp']) . ' → ' . sync_fmt_num($it['pvp']);
    if (($ant['estado'] ?? '') !== $it['estado']) $p[] = 'estado ' . ($ant['estado'] ?? '') . ' → ' . $it['estado'];
    if (trim($ant['descripcion'] ?? '') !== $it['descripcion']) $p[] = 'título: «' . mb_substr($ant['descripcion'] ?? '', 0, 60) . '» → «' . mb_substr($it['descripcion'], 0, 60) . '»';
    // (sin categoría: la sync ya no la modifica en productos existentes)
    return implode(' · ', $p);
}

function sync_detalle_woo($cambios) {
    $etq = ['regular_price' => 'precio', 'sale_price' => 'precio promo', 'stock_status' => 'stock', 'status' => 'estado en tienda',
            'global_unique_id' => 'código de barras', 'meta_ean' => 'EAN', 'name' => 'título'];
    $p = [];
    foreach ($cambios as $campo => $v) {
        $a = is_scalar($v['antes'] ?? null) ? (string)$v['antes'] : json_encode($v['antes'] ?? '');
        $d = is_scalar($v['despues'] ?? null) ? (string)$v['despues'] : json_encode($v['despues'] ?? '');
        if (in_array($campo, ['regular_price', 'sale_price'], true)) { $a = $a === '' ? '—' : sync_fmt_num($a); $d = sync_fmt_num($d); }
        $p[] = ($etq[$campo] ?? $campo) . ' ' . ($a === '' ? '—' : mb_substr($a, 0, 40)) . ' → ' . mb_substr($d, 0, 40);
    }
    return implode(' · ', $p);
}

// Autorrenovación de la clave de Odoo (las claves vencen como máximo a los 3 meses): unos días antes
// de que venza, la propia clave crea una nueva (res.users.apikeys/generate, probado en TEST el 28/11/2026),
// se verifica que funcione y se guarda en la tabla config. Odoo NO permite revocar la vieja por API:
// queda hasta que venza sola. Si en db.php se carga a mano otra clave, esa pasa a mandar.
if (!defined('ODOO_RENOVAR_ANTES_DIAS')) define('ODOO_RENOVAR_ANTES_DIAS', intval(getenv('ODOO_RENOVAR_ANTES_DIAS') ?: 14));
if (!defined('ODOO_CLAVE_DIAS'))         define('ODOO_CLAVE_DIAS', intval(getenv('ODOO_CLAVE_DIAS') ?: 85));

function odoo_configurado() {
    return ODOO_BASE_URL !== '' && ODOO_API_KEY !== '';
}

// Clave que usa odoo_call(): la renovada (guardada en config) mientras siga siendo "hija" de la de db.php, o la de db.php.
function odoo_key_activa($set = null) {
    static $k = null;
    if ($set !== null) $k = $set;
    return $k ?? ODOO_API_KEY;
}

function odoo_cargar_clave($db) {
    $cfg = [];
    $r = $db->query("SELECT clave, valor FROM config WHERE clave IN ('odoo_api_key','odoo_api_key_origen')");
    if ($r) while ($row = $r->fetch_assoc()) $cfg[$row['clave']] = $row['valor'];
    if (!empty($cfg['odoo_api_key']) && !empty($cfg['odoo_api_key_origen'])
        && hash_equals($cfg['odoo_api_key_origen'], hash('sha256', ODOO_API_KEY))) {
        odoo_key_activa($cfg['odoo_api_key']);
    }
}

// Lee el vencimiento de la clave (claves del propio usuario, vía API) y, si $renovar y falta poco, la renueva.
// Nunca corta el sync: cualquier problema queda en config.odoo_clave_estado y se muestra en Configuración.
function odoo_gestionar_clave($db, $renovar) {
    $guardar = function ($k, $v) use ($db) {
        $st = $db->prepare("INSERT INTO config (clave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor=?");
        $st->bind_param('sss', $k, $v, $v);
        $st->execute();
    };
    $leido = false; // si la clave ni se puede leer, ya avisa la sync misma (no mandar dos WhatsApp por lo mismo)
    try {
        $uid = odoo_call('res.users', 'context_get', [])['uid'] ?? null;
        if (!$uid) throw new Exception('no se pudo identificar al usuario de la clave');
        $claves = odoo_call('res.users.apikeys', 'search_read', [
            'domain' => [['user_id', '=', $uid]],
            'fields' => ['name', 'expiration_date'],
        ]);
        $leido = true;
        // El usuario puede tener varias claves (la del bot de Manager, otras plataformas). Una vez renovada,
        // la nuestra es la de nombre catalogo-tb-* con vencimiento más lejano; antes de la primera renovación
        // no hay forma de saber cuál es (Odoo no lo dice), así que se toma la que vence primero entre las
        // vigentes: avisar/renovar de más es inocuo, de menos no. Y se renueva a lo sumo 1 vez por día,
        // para no llenar de claves (máx. 10 programáticas) si algo se comporta raro.
        $propias = null; $prox = null; $sinVencimiento = false;
        foreach ($claves as $c) {
            if (empty($c['expiration_date'])) { $sinVencimiento = true; continue; }
            $t = strtotime($c['expiration_date'] . ' UTC');
            if ($t === false || $t <= time()) continue;
            if (strpos((string)$c['name'], 'catalogo-tb-') === 0 && ($propias === null || $t > $propias)) $propias = $t;
            if ($prox === null || $t < $prox) $prox = $t;
        }
        if ($propias !== null) $prox = $propias;
        if ($prox === null) {
            $guardar('odoo_clave_expira', '');
            $guardar('odoo_clave_estado', $sinVencimiento ? 'clave sin vencimiento' : 'ERROR: no hay claves vigentes para leer el vencimiento');
            return;
        }
        $guardar('odoo_clave_expira', gmdate('Y-m-d H:i:s', $prox));
        $dias = ($prox - time()) / 86400;
        if (!$renovar || $dias > ODOO_RENOVAR_ANTES_DIAS) {
            $guardar('odoo_clave_estado', 'ok');
            if ($renovar) alerta_recuperacion($db, 'clave_odoo', 'Clave de Odoo');
            return;
        }
        $ult = $db->query("SELECT valor FROM config WHERE clave='odoo_clave_renovada'")->fetch_assoc();
        if ($ult && strtotime($ult['valor']) > time() - 86400) { $guardar('odoo_clave_estado', 'ok'); return; }
        // Las dos syncs (mayorista y minorista) pueden correr a la vez: solo una renueva
        $lk = $db->query("SELECT GET_LOCK('odoo_clave_lock', 0) AS l")->fetch_assoc();
        if (!$lk || $lk['l'] != 1) return;

        $nuevaExp = gmdate('Y-m-d H:i:s', time() + ODOO_CLAVE_DIAS * 86400);
        $nueva = odoo_call('res.users.apikeys', 'generate', [
            'key' => odoo_key_activa(),
            'name' => 'catalogo-tb-' . date('Y-m-d'),
            'scope' => null,
            'expiration_date' => $nuevaExp,
        ]);
        if (!is_string($nueva) || strlen($nueva) < 20) throw new Exception('Odoo no devolvió una clave válida');
        odoo_call('res.users', 'context_get', [], $nueva); // la nueva tiene que funcionar ANTES de reemplazar la actual
        $guardar('odoo_api_key', $nueva);
        $guardar('odoo_api_key_origen', hash('sha256', ODOO_API_KEY));
        odoo_key_activa($nueva);
        $guardar('odoo_clave_expira', $nuevaExp);
        $guardar('odoo_clave_renovada', date('Y-m-d H:i:s'));
        $guardar('odoo_clave_estado', 'renovada automáticamente');
        alerta_recuperacion($db, 'clave_odoo', 'Clave de Odoo');
    } catch (Exception $e) {
        $guardar('odoo_clave_estado', 'ERROR: ' . substr($e->getMessage(), 0, 200));
        if ($renovar && $leido) alerta_falla($db, 'clave_odoo', 'Clave de Odoo', 'No se pudo renovar la clave de Odoo: ' . substr($e->getMessage(), 0, 200), 1440);
    } finally {
        $db->query("SELECT RELEASE_LOCK('odoo_clave_lock')");
    }
}

// Devuelve ['fuente' => 'odoo'|'manager', 'token' => token de Manager o null].
// Si nadie eligió fuente todavía (no hay fila en config) se usa Odoo cuando está
// configurado y Manager si no, para no romper un deploy hecho antes de cargar la
// clave. Si se eligió Odoo explícitamente y falta la clave, falla fuerte (no
// cambia de fuente en silencio).
function sync_contexto($db, $clave = null) {
    $row = $db->query("SELECT valor FROM config WHERE clave='sync_fuente'")->fetch_assoc();
    $pedida = $row ? $row['valor'] : null;
    if ($pedida === null) $pedida = odoo_configurado() ? 'odoo' : 'manager';
    if ($pedida === 'odoo') {
        if (!odoo_configurado()) throw new Exception('La fuente es Odoo pero faltan ODOO_BASE_URL / ODOO_API_KEY en db.php. Cargalas o cambiá la fuente a Manager en Configuración.');
        odoo_cargar_clave($db);
        // $clave: 'leer' = solo actualizar el vencimiento; 'renovar' = además renovar si falta poco (apply/cron, con el candado tomado)
        if ($clave === 'leer' || $clave === 'renovar') odoo_gestionar_clave($db, $clave === 'renovar');
        return ['fuente' => 'odoo', 'token' => null];
    }
    return ['fuente' => 'manager', 'token' => manager_login()];
}

function odoo_call($model, $method, $body, $key = null) {
    $base = rtrim(ODOO_BASE_URL, '/');
    if (substr($base, -7) !== '/json/2') $base .= '/json/2';
    $ch = curl_init("$base/$model/$method");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: bearer ' . ($key ?? odoo_key_activa()), 'Content-Type: application/json', 'User-Agent: travelblue-catalogo-sync']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($err) throw new Exception("Odoo $model/$method falló: $err");
    $data = json_decode($resp, true);
    if ($code !== 200) {
        $msg = is_array($data) ? ($data['message'] ?? $data['name'] ?? '') : '';
        if ($code === 401 || $code === 403) $msg = 'clave de API inválida, vencida o sin permisos' . ($msg ? " ($msg)" : '');
        throw new Exception("Odoo $model/$method HTTP $code: $msg");
    }
    return $data;
}

// Marca de un producto de Odoo: gana x_marca si está cargada (y entonces solo
// cuenta si es una de las 3); si está vacía, se deduce del nombre (en Manager
// el nombre termina con la marca; hoy x_marca queda vacía en muchos AGOTADOS).
function odoo_marca_de($t) {
    $x = strtoupper(trim((string)($t['x_marca'] ?? '')));
    if ($x !== '') return in_array($x, MANAGER_MARCAS, true) ? $x : null;
    $name = strtoupper((string)($t['name'] ?? ''));
    $mejor = null; $pos = -1;
    foreach (MANAGER_MARCAS as $m) {
        $p = strripos($name, $m);
        if ($p !== false && $p > $pos) { $pos = $p; $mejor = $m; }
    }
    return $mejor;
}

// Trae de Odoo, UNA vez por corrida, todos los productos de las 3 marcas con
// sus precios, ya agrupados por marca y con la misma forma que devuelve
// manager_fetch_marca(). Solo lectura. Productos sin ningún precio mayorista
// se omiten (nunca se pisa un precio con vacío).
function odoo_fetch_todo() {
    static $cache = null, $falla = null;
    if ($cache !== null) return $cache;
    if ($falla !== null) throw new Exception($falla);
    try {
        $cond = [];
        foreach (MANAGER_MARCAS as $m) { $cond[] = ['x_marca', '=ilike', $m]; $cond[] = ['name', 'ilike', $m]; }
        $dominio = array_merge(array_fill(0, count($cond) - 1, '|'), $cond);
        $tmpls = odoo_call('product.template', 'search_read', [
            'domain' => $dominio,
            'fields' => ['default_code', 'name', 'categ_id', 'x_marca', 'is_published', 'barcode'],
        ]);

        $porId = [];
        foreach ($tmpls as $t) {
            $codigo = trim((string)($t['default_code'] ?? ''));
            if ($codigo === '' || odoo_marca_de($t) === null) continue;
            $porId[$t['id']] = $t;
        }

        $precios = [];
        if ($porId) {
            $items = odoo_call('product.pricelist.item', 'search_read', [
                'domain' => [['product_tmpl_id', 'in', array_keys($porId)],
                             ['pricelist_id', 'in', [ODOO_LISTA_MAYORISTA, ODOO_LISTA_MAYORISTA_SIN_IVA, ODOO_LISTA_PVP]],
                             ['applied_on', '=', '1_product']],
                'fields' => ['product_tmpl_id', 'pricelist_id', 'fixed_price'],
            ]);
            foreach ($items as $it) {
                $precios[$it['product_tmpl_id'][0]][$it['pricelist_id'][0]] = floatval($it['fixed_price']);
            }
        }

        $resultado = array_fill_keys(MANAGER_MARCAS, []);
        $omitidos = array_fill_keys(MANAGER_MARCAS, 0);
        foreach ($porId as $id => $t) {
            $marca = odoo_marca_de($t);
            $pl = $precios[$id] ?? [];
            $may = $pl[ODOO_LISTA_MAYORISTA] ?? (isset($pl[ODOO_LISTA_MAYORISTA_SIN_IVA]) ? round($pl[ODOO_LISTA_MAYORISTA_SIN_IVA] * ODOO_IVA, 2) : null);
            if ($may === null) { $omitidos[$marca]++; continue; }
            $categ = trim((string)($t['categ_id'][1] ?? ''));
            $partes = explode(' / ', $categ);
            $rubro = trim(end($partes));
            $resultado[$marca][] = [
                'codigo' => trim($t['default_code']),
                'descripcion' => manager_limpiar_descripcion($t['name'] ?? '', $marca),
                'categoria' => manager_categoria($marca, $rubro),
                'estado' => !empty($t['is_published']) ? 'DISPONIBLE' : 'AGOTADO',
                'codigo_barras' => trim((string)($t['barcode'] ?? '')) ?: null,
                'marca_manager' => $marca,
                'rubro_manager' => $rubro,
                'precio_mayorista' => round($may, 2),
                'pvp' => isset($pl[ODOO_LISTA_PVP]) ? round($pl[ODOO_LISTA_PVP] * ODOO_IVA, 2) : null,
            ];
        }
        $cache = ['items' => $resultado, 'omitidos' => $omitidos];
        return $cache;
    } catch (Exception $e) {
        $falla = $e->getMessage();
        throw $e;
    }
}

function odoo_fetch_marca($marca) {
    $todo = odoo_fetch_todo();
    return $todo['items'][$marca] ?? [];
}

// Foto de un producto NUEVO desde Odoo (image_1920). null si no tiene o falla.
function odoo_fetch_foto($codigo) {
    try {
        $r = odoo_call('product.template', 'search_read', [
            'domain' => [['default_code', '=', $codigo]],
            'fields' => ['image_1920'],
            'limit' => 1,
        ]);
        $b64 = $r[0]['image_1920'] ?? false;
        if (!$b64) return null;
        return foto_guardar_desde_binario(base64_decode($b64), $codigo);
    } catch (Exception $e) {
        return null;
    }
}

// TODAS las fotos de un producto desde Odoo (principal + galería), ya procesadas para WooCommerce.
// Cualquier falla se saltea: nunca frena el alta del producto.
function odoo_fetch_todas_fotos($codigo) {
    $binarios = [];
    try {
        $r = odoo_call('product.template', 'search_read', [
            'domain' => [['default_code', '=', $codigo]],
            'fields' => ['image_1920'],
            'limit' => 1,
        ]);
        if (!$r) return [];
        $crudas = [];
        if (!empty($r[0]['image_1920'])) $crudas[] = $r[0]['image_1920'];
        try {
            $extra = odoo_call('product.image', 'search_read', [
                'domain' => [['product_tmpl_id', '=', $r[0]['id']]],
                'fields' => ['image_1920', 'sequence'],
                'order' => 'sequence, id',
            ]);
            foreach ($extra as $e) if (!empty($e['image_1920'])) $crudas[] = $e['image_1920'];
        } catch (Exception $e) { /* sin galería: se usa solo la principal */ }
        foreach ($crudas as $b64) {
            try {
                $proc = woo_procesar_imagen_bytes(base64_decode($b64));
                if ($proc) $binarios[] = $proc;
            } catch (Exception $e) { }
        }
    } catch (Exception $e) { }
    return $binarios;
}

function sync_fetch_todas_fotos($ctx, $codigo) {
    return $ctx['fuente'] === 'odoo' ? odoo_fetch_todas_fotos($codigo) : manager_fetch_todas_fotos($ctx['token'], $codigo);
}

function sync_fetch_marca($ctx, $marca) {
    return $ctx['fuente'] === 'odoo' ? odoo_fetch_marca($marca) : manager_fetch_marca($ctx['token'], $marca);
}

function sync_fetch_foto($ctx, $codigo) {
    return $ctx['fuente'] === 'odoo' ? odoo_fetch_foto($codigo) : manager_fetch_foto($ctx['token'], $codigo);
}

function manager_login() {
    $ch = curl_init(MANAGER_API_URL . '/Api/Login/LoginUsuarioEmpresa');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json; charset=utf-8']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'CodigoUsuario' => MANAGER_API_USER,
        'Contraseña' => MANAGER_API_PASS,
        'IDEmpresa' => MANAGER_IDEMPRESA,
    ], JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err) throw new Exception("Login Manager falló: $err");
    $data = json_decode($resp, true);
    if (empty($data['Token'])) throw new Exception("Login Manager sin token: " . ($data['ErrMessage'] ?? 'desconocido'));
    return $data['Token'];
}

function manager_call_raw($token, $endpoint, $body) {
    $ch = curl_init(MANAGER_API_URL . $endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json; charset=utf-8', 'Authorization: Bearer ' . $token]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err) throw new Exception("Manager $endpoint falló: $err");
    $data = json_decode($resp, true);
    if (($data['ErrCode'] ?? null) !== 200) throw new Exception("Manager $endpoint error: " . ($data['ErrMessage'] ?? 'desconocido'));
    return $data['Data'] ?? [];
}

// GetDTxxx (listados con paginación) — la mayoría de los endpoints de Manager.
function manager_call($token, $endpoint, $body) {
    $data = manager_call_raw($token, $endpoint, $body);
    return $data['DT']['data'] ?? [];
}

function manager_filtro_texto($valor) {
    return [
        '$type' => 'UpSoft.Framework.Data.Filters.FilterText, UpSoft.Framework.Data',
        'Criteria' => 0,
        'Value' => $valor,
        'ArrayValue' => ['$type' => 'System.Collections.Generic.List`1[[System.String, mscorlib]], mscorlib', '$values' => ['']],
        'FieldName' => '',
        'ActiveFilter' => true,
    ];
}
function manager_filtro_numero($valor) {
    return [
        '$type' => 'UpSoft.Framework.Data.Filters.FilterNumber, UpSoft.Framework.Data',
        'Criteria' => 0, 'Value1' => $valor, 'Value2' => 0.0, 'FieldName' => '', 'ActiveFilter' => true,
    ];
}
function manager_dict_filtros($filtros) {
    return array_merge([
        '$type' => 'System.Collections.Generic.Dictionary`2[[System.String, mscorlib],[UpSoft.Framework.Data.Filters.BaseFilter, UpSoft.Framework.Data]], mscorlib',
    ], $filtros);
}

// Categoría del catálogo a partir de Marca/Rubro de Manager — regla confirmada 27/08/2026
function manager_categoria($marca, $rubro) {
    if (strtoupper(trim($marca)) !== 'TRAVEL BLUE') return strtoupper(trim($marca));
    $rubro = strtoupper(trim($rubro));
    if ($rubro === 'MOCHILAS') return 'MOCHILAS';
    if ($rubro === 'EQUIPAJES') return 'VALIJAS';
    return 'ACCESORIOS';
}

// Saca solo la mención literal de la marca de la descripción — regla confirmada 27/08/2026
function manager_limpiar_descripcion($desc, $marca) {
    $desc = trim($desc);
    $desc = preg_replace('/\s*' . preg_quote($marca, '/') . '\s*/i', ' ', $desc);
    return trim(preg_replace('/\s+/', ' ', $desc));
}

// Trae y transforma los artículos de una marca: descripción, categoría, estado
// (desde Sube) + precio mayorista/PVP de las 2 listas relevantes. Devuelve
// codigo => datos ya listos para comparar/aplicar contra la tabla productos.
// Trae la foto principal (Orden=1) de un artículo desde Manager, la procesa
// con el mismo pipeline que upload.php (800x800, fondo blanco, JPEG 85%) y la
// guarda en imgs/<codigo>.jpeg. Devuelve la ruta relativa o null si no hay
// foto / falla — nunca debe frenar la creación del producto por esto.
// Solo se usa para productos NUEVOS — nunca pisa la foto de uno ya existente.
function manager_fetch_foto($token, $codigo) {
    try {
        $imgs = manager_call($token, '/Api/ECommerce/GetDTArticulosImagenes', [
            'DTRequest' => ['draw' => 1, 'order' => [], 'start' => 0, 'length' => 50],
            'DefinicionTablaFiltros' => false,
            'CalculaTotales' => false,
            'ListFilters' => manager_dict_filtros(['CodigoArticulo' => manager_filtro_texto($codigo)]),
        ]);
        $principal = null;
        foreach ($imgs as $img) {
            if (intval($img['Orden'] ?? 0) === 1) { $principal = $img; break; }
        }
        if (!$principal || empty($principal['PasoImagen'])) return null;

        $imgData = manager_call_raw($token, '/Api/Image/GetImage', ['ImageFullPath' => $principal['PasoImagen']]);
        if (empty($imgData['ImageContent'])) return null;

        return foto_guardar_desde_binario(base64_decode($imgData['ImageContent']), $codigo);
    } catch (Exception $e) {
        return null;
    }
}

// Mismo pipeline que upload.php (800x800, fondo blanco, JPEG 85%) → imgs/<codigo>.jpeg.
// Compartido por las dos fuentes (Manager y Odoo). Devuelve la ruta relativa o null.
function foto_guardar_desde_binario($binario, $codigo) {
    $src = @imagecreatefromstring($binario);
    if (!$src) return null;

    $ow = imagesx($src); $oh = imagesy($src);
    $ratio = min(800 / $ow, 800 / $oh);
    $nw = intval($ow * $ratio); $nh = intval($oh * $ratio);
    $ox = intval((800 - $nw) / 2); $oy = intval((800 - $nh) / 2);
    $dst = imagecreatetruecolor(800, 800);
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefill($dst, 0, 0, $white);
    imagecopyresampled($dst, $src, $ox, $oy, 0, 0, $nw, $nh, $ow, $oh);

    $filename = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $codigo) . '.jpeg';
    $dir = __DIR__ . '/imgs/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $guardado = imagejpeg($dst, $dir . $filename, 85);
    imagedestroy($src);
    imagedestroy($dst);

    return $guardado ? 'imgs/' . $filename : null;
}

function manager_fetch_marca($token, $marca) {
    $articulos = manager_call($token, '/Api/articulo/GetDTArticulos', [
        'DTRequest' => ['draw' => 1, 'order' => [], 'start' => 0, 'length' => 5000],
        'DefinicionTablaFiltros' => false,
        'CalculaTotales' => false,
        'ListFilters' => manager_dict_filtros(['Marca' => manager_filtro_texto($marca)]),
    ]);

    $items = [];
    foreach ($articulos as $a) {
        $codigo = trim($a['CodigoArticulo'] ?? '');
        if ($codigo === '') continue;
        $items[$codigo] = [
            'codigo' => $codigo,
            'descripcion' => manager_limpiar_descripcion($a['Descripcion'] ?? '', $marca),
            'categoria' => manager_categoria($marca, $a['Rubro'] ?? ''),
            'estado' => !empty($a['Sube']) ? 'DISPONIBLE' : 'AGOTADO',
            'codigo_barras' => trim($a['CodigoAuxiliar'] ?? '') ?: null,
            'marca_manager' => $marca,
            'rubro_manager' => $a['Rubro'] ?? '',
            'precio_mayorista' => null,
            'pvp' => null,
        ];
    }

    $listas = [MANAGER_LISTA_MAYORISTA => 'precio_mayorista', MANAGER_LISTA_PVP => 'pvp'];
    foreach ($listas as $idLista => $campo) {
        $precios = manager_call($token, '/Api/articulo/GetDTArticulosPrecioExistencia', [
            'DTRequest' => ['draw' => 1, 'order' => [], 'start' => 0, 'length' => 5000],
            'DefinicionTablaFiltros' => false,
            'CalculaTotales' => false,
            'ListFilters' => manager_dict_filtros([
                'IDListaPrecio' => manager_filtro_numero($idLista),
                'IDDeposito' => manager_filtro_numero(0),
                'IDCliente' => manager_filtro_numero(0),
                'IDProveedor' => manager_filtro_numero(0),
                'IDMonedaComprobante' => manager_filtro_numero(1),
                'FactorCotizacionMonCompMonLP' => manager_filtro_numero(1.0),
                'Marca' => manager_filtro_texto($marca),
            ]),
        ]);
        foreach ($precios as $p) {
            $codigo = trim($p['CodigoArticulo'] ?? '');
            if (isset($items[$codigo]) && isset($p['PrecioFinalLP'])) {
                $items[$codigo][$campo] = round(floatval($p['PrecioFinalLP']), 2);
            }
        }
    }

    return array_values($items);
}

// Compara los artículos ya transformados de las 3 marcas contra la tabla
// productos (por código) y arma el diff, sin escribir nada. $porMarca sale
// con ok/error por marca para no perder fallas parciales en silencio.
function manager_sync_diff($db, $ctx) {
    $porMarca = [];
    $actualiza = [];
    $nuevos = [];
    $sinCambios = [];
    // Códigos que se borraron o rechazaron a mano: el sync no los vuelve a crear
    $descartados = [];
    $rd = $db->query("SELECT codigo FROM sync_descartados");
    if ($rd) while ($d = $rd->fetch_assoc()) $descartados[$d['codigo']] = true;
    foreach (MANAGER_MARCAS as $marca) {
        try {
            $items = sync_fetch_marca($ctx, $marca);
            $omitidos = $ctx['fuente'] === 'odoo' ? (odoo_fetch_todo()['omitidos'][$marca] ?? 0) : 0;
            $porMarca[$marca] = ['ok' => true, 'mensaje' => $omitidos ? "$omitidos producto(s) sin precio en Odoo, omitidos" : null, 'cantidad' => count($items)];
            foreach ($items as $it) {
                if (in_array(strtoupper(trim($it['rubro_manager'] ?? '')), MAYORISTA_RUBROS_EXCLUIDOS, true)) continue;
                $chk = $db->prepare("SELECT id,descripcion,categoria,precio_mayorista,pvp,estado,codigo_barras FROM productos WHERE codigo=?");
                $chk->bind_param('s', $it['codigo']);
                $chk->execute();
                $existing = $chk->get_result()->fetch_assoc();
                if ($existing) {
                    // La categoría se toma de Odoo SOLO al crear el producto (decidido el 11/12/2026): en uno
                    // ya existente es del catálogo, la cambia quien lo administra desde el panel y la sync no
                    // la pisa. Antes cada corrida revertía las categorías movidas a mano (ej. 3068 y 3065).
                    // Se muestra la categoría actual para que la vista previa no marque un cambio que no se aplica.
                    $it['categoria'] = trim($existing['categoria']);
                    // Diferencias de menos de 5 centavos son redondeo entre sistemas (el catálogo muestra el precio
                    // sin decimales): no cuentan como cambio de precio.
                    $cambia = abs(floatval($existing['precio_mayorista']) - floatval($it['precio_mayorista'])) >= 0.05
                        || abs(floatval($existing['pvp']) - floatval($it['pvp'])) >= 0.05
                        || $existing['estado'] !== $it['estado']
                        || trim($existing['descripcion']) !== $it['descripcion'];
                    if ($cambia) {
                        $actualiza[] = array_merge($it, [
                            'id' => $existing['id'],
                            '_anterior' => [
                                'descripcion' => trim($existing['descripcion']),
                                'categoria' => trim($existing['categoria']),
                                'precio_mayorista' => round(floatval($existing['precio_mayorista']), 2),
                                'pvp' => round(floatval($existing['pvp']), 2),
                                'estado' => $existing['estado'],
                            ],
                        ]);
                    } else {
                        $sinCambios[] = array_merge($it, ['id' => $existing['id']]);
                    }
                } elseif (!isset($descartados[$it['codigo']])) {
                    $nuevos[] = $it;
                }
            }
        } catch (Exception $e) {
            $porMarca[$marca] = ['ok' => false, 'mensaje' => $e->getMessage(), 'cantidad' => 0];
        }
    }
    return ['por_marca' => $porMarca, 'actualiza' => $actualiza, 'nuevos' => $nuevos, 'sin_cambios' => $sinCambios];
}

// Aplica un diff ya calculado. $modo determina qué pasa con los productos
// nuevos: 'automatico' los crea directo, 'semiautomatico'/'manual' los deja
// en manager_sync_pendientes para aprobación.
function manager_sync_aplicar($db, $diff, $modo, $runId, $ctx) {
    $actualizados = 0; $nuevosCreados = 0; $nuevosPendientes = 0;

    // Fuera del modo manual (donde el admin eligió a mano en el preview) los productos nuevos
    // que NO están publicados/disponibles no se crean solos (decidido el 21/11/2026).
    if ($modo !== 'manual') {
        $diff['nuevos'] = array_values(array_filter($diff['nuevos'], function ($it) {
            return $it['estado'] === 'DISPONIBLE';
        }));
    }

    foreach ($diff['actualiza'] as $it) {
        $prevStmt = $db->prepare("SELECT codigo,descripcion,categoria,precio_mayorista,pvp,estado,codigo_barras,mostrar,multiplo FROM productos WHERE id=?");
        $prevStmt->bind_param('i', $it['id']);
        $prevStmt->execute();
        $prev = $prevStmt->get_result()->fetch_assoc();
        if ($prev) {
            $prevJson = json_encode($prev, JSON_UNESCAPED_UNICODE);
            $snap = $db->prepare("INSERT INTO import_snapshots (import_id, codigo, accion, datos_anteriores) VALUES (?,?,'updated',?)");
            $snap->bind_param('sss', $runId, $it['codigo'], $prevJson);
            $snap->execute();
        }
        // Sin categoría a propósito: en productos existentes la sync no la toca (ver manager_sync_diff).
        $stmt = $db->prepare("UPDATE productos SET descripcion=?,precio_mayorista=?,pvp=?,estado=? WHERE id=?");
        $stmt->bind_param('sddsi', $it['descripcion'], $it['precio_mayorista'], $it['pvp'], $it['estado'], $it['id']);
        if ($stmt->execute()) {
            $actualizados++;
            sync_registrar_cambio($db, $runId, 'mayorista', $it['codigo'], $it['descripcion'], 'actualizado', $prev ? sync_detalle_mayorista($prev, $it) : '');
        }
    }

    foreach ($diff['nuevos'] as $it) {
        // Solo semiautomático encola para aprobación — en manual, esta función
        // se llama recién DESPUÉS de que el admin ya revisó y confirmó el
        // preview (que incluye los nuevos), así que ahí ya está "aprobado".
        if ($modo !== 'semiautomatico') {
            $catStmt = $db->prepare("INSERT IGNORE INTO categorias (nombre) VALUES (?)");
            $catStmt->bind_param('s', $it['categoria']);
            $catStmt->execute();

            $snap = $db->prepare("INSERT INTO import_snapshots (import_id, codigo, accion, datos_anteriores) VALUES (?,?,'inserted',NULL)");
            $snap->bind_param('ss', $runId, $it['codigo']);
            $snap->execute();

            $foto = sync_fetch_foto($ctx, $it['codigo']);
            $o = 0; $multiplo = 1;
            $stmt = $db->prepare("INSERT INTO productos (codigo,descripcion,categoria,precio_mayorista,pvp,estado,orden,multiplo,codigo_barras,foto) VALUES (?,?,?,?,?,?,?,?,?,?)");
            $stmt->bind_param('sssddsiiss', $it['codigo'], $it['descripcion'], $it['categoria'], $it['precio_mayorista'], $it['pvp'], $it['estado'], $o, $multiplo, $it['codigo_barras'], $foto);
            if ($stmt->execute()) {
                $nuevosCreados++;
                sync_registrar_cambio($db, $runId, 'mayorista', $it['codigo'], $it['descripcion'], 'nuevo', 'alta · ' . $it['categoria'] . ' · ' . $it['estado'] . ' · mayorista ' . sync_fmt_num($it['precio_mayorista']) . ' · PVP ' . sync_fmt_num($it['pvp']));
            }
        } else {
            $stmt = $db->prepare("INSERT INTO manager_sync_pendientes (codigo,descripcion,categoria,precio_mayorista,pvp,estado,codigo_barras,marca_manager,rubro_manager) VALUES (?,?,?,?,?,?,?,?,?)");
            $stmt->bind_param('sssddssss', $it['codigo'], $it['descripcion'], $it['categoria'], $it['precio_mayorista'], $it['pvp'], $it['estado'], $it['codigo_barras'], $it['marca_manager'], $it['rubro_manager']);
            if ($stmt->execute()) {
                $nuevosPendientes++;
                sync_registrar_cambio($db, $runId, 'mayorista', $it['codigo'], $it['descripcion'], 'pendiente', 'producto nuevo esperando tu aprobación (Pendientes Manager)');
            }
        }
    }

    foreach ($diff['por_marca'] as $marca => $r) {
        $nuevosMarca = 0;
        foreach ($diff['nuevos'] as $it) if ($it['marca_manager'] === $marca) $nuevosMarca++;
        $actualizaMarca = 0;
        foreach ($diff['actualiza'] as $it) if ($it['marca_manager'] === $marca) $actualizaMarca++;
        $log = $db->prepare("INSERT INTO manager_sync_log (run_id, marca, ok, mensaje, actualizados, nuevos) VALUES (?,?,?,?,?,?)");
        $ok = $r['ok'] ? 1 : 0;
        $log->bind_param('ssisii', $runId, $marca, $ok, $r['mensaje'], $actualizaMarca, $nuevosMarca);
        $log->execute();
    }

    // Qué fuente se usó en la última corrida (se muestra en Configuración → Sincronización)
    $fuenteUsada = $ctx['fuente'];
    $cf = $db->prepare("INSERT INTO config (clave, valor) VALUES ('manager_sync_fuente_ultima', ?) ON DUPLICATE KEY UPDATE valor=?");
    $cf->bind_param('ss', $fuenteUsada, $fuenteUsada);
    $cf->execute();

    return ['actualizados' => $actualizados, 'nuevos_creados' => $nuevosCreados, 'nuevos_pendientes' => $nuevosPendientes];
}

// ── Sync minorista con WooCommerce (travelblue.com.ar) ──────────────────────
// Solo marca Travel Blue (Anomeo/Slooth son exclusivos del catálogo mayorista,
// aclarado por Mauricio 07/09/2026). Reglas ya validadas hoy contra producción
// real por el tool Python travelblue_woocommerce_sync/ (mismo repo de scripts,
// carpeta hermana) antes de portarlas acá.
define('WOO_MARCA', 'TRAVEL BLUE');
define('WOO_LISTA_PRECIO', 1); // Público General
define('WOO_RUBROS_EXCLUIDOS', ['EXHIBIDORES', 'CONCEPTOS']); // mobiliario de punto de venta / conceptos de facturación, no productos vendibles

// Progreso de la corrida del cron minorista, para poder ver desde afuera si avanza, cuánto
// tarda cada pedido a la tienda y dónde se corta (woo_indice_cache, clave 'estado'; lo leen woo_sync_estado y woo_sync_log_ultimo).
// Solo se activa cuando el cron fijó $GLOBALS['woo_deadline']; nunca rompe la sync.
function woo_progreso_guardar($estado) {
    try {
        $db = $GLOBALS['db'] ?? null;
        if (!$db) return;
        $v = json_encode($estado, JSON_UNESCAPED_UNICODE);
        // En woo_indice_cache (LONGTEXT) y no en config: config.valor es VARCHAR(255) y el estado
        // (con el modo del índice y el último error) se pasa de ese largo y quedaba cortado.
        $st = $db->prepare("INSERT INTO woo_indice_cache (clave, data, hasta, completo) VALUES ('estado', ?, '', NOW()) ON DUPLICATE KEY UPDATE data=VALUES(data)");
        $st->bind_param('s', $v);
        $st->execute();
    } catch (Throwable $e) { }
}

function woo_progreso_registrar($method, $path, $seg, $httpCode, $err) {
    if (empty($GLOBALS['woo_deadline']) || !isset($GLOBALS['woo_estado'])) return;
    $e = &$GLOBALS['woo_estado'];
    $e['llamadas'] = ($e['llamadas'] ?? 0) + 1;
    $e['seg_tienda'] = round(($e['seg_tienda'] ?? 0) + $seg, 1);
    if ($seg > ($e['max_seg'] ?? 0)) { $e['max_seg'] = round($seg, 1); $e['max_en'] = "$method $path"; }
    if ($err !== '' || $httpCode >= 400) { $e['errores'] = ($e['errores'] ?? 0) + 1; $e['ultimo_error'] = mb_substr(($err !== '' ? $err : "http $httpCode") . " en $method $path", 0, 160); }
    $e['ultimo'] = "$method $path";
    $e['actualizado'] = date('Y-m-d H:i:s');
    woo_progreso_guardar($e);
}

function woo_call($method, $path, $body = null, $query = null) {
    $url = WOO_STORE_URL . '/wp-json/wc/v3' . $path;
    if ($query) $url .= '?' . http_build_query($query);
    // Un POST (alta) NO se reintenta: si el primer intento llegó a crear el producto y solo
    // se perdió la respuesta, reintentar duplicaría el alta. GET y PUT son idempotentes.
    $maxIntentos = ($method === 'GET' || $method === 'PUT') ? 3 : 1;
    for ($intento = 1; ; $intento++) {
        // Tope de tiempo de toda la corrida (lo fija el cron): mejor una falla con aviso que
        // una corrida colgada media hora reteniendo el candado y golpeando la tienda.
        if (!empty($GLOBALS['woo_deadline']) && time() > $GLOBALS['woo_deadline']) {
            throw new Exception('La sincronización minorista superó el tiempo máximo y se cortó (la tienda responde muy lento)');
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_USERPWD, WOO_CONSUMER_KEY . ':' . WOO_CONSUMER_SECRET);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json; charset=utf-8']);
        // Sin User-Agent propio, PHP/cURL no manda ninguno y el anti-bot del hosting de la tienda
        // (SiteGround) lo trata como sospechoso. Identificarse claro ayuda a que no lo desafíe.
        curl_setopt($ch, CURLOPT_USERAGENT, 'TravelBlue-Catalogo-Sync/1.0 (+https://bagsstore.com.ar/travelblue/)');
        // Encabezado con el que SiteGround marca su desafío anti-bot (sg-captcha: challenge).
        $sgCaptcha = '';
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($c, $linea) use (&$sgCaptcha) {
            if (stripos($linea, 'sg-captcha:') === 0) $sgCaptcha = trim(substr($linea, 11));
            return strlen($linea);
        });
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        $t0 = microtime(true);
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        woo_progreso_registrar($method, $path, microtime(true) - $t0, $httpCode, $err);
        // Cortes transitorios de la tienda (SSL reseteado, 502/503/504, 429): esperar y reintentar.
        // También el 202 con desafío anti-bot (incidente 06/12/2026: la tienda respondía 202 con una
        // página de ~240 bytes en vez del JSON, de forma intermitente; al rato volvía a andar).
        $desafio = $httpCode === 202 || $sgCaptcha !== '';
        $transitorio = $err !== '' || $desafio || in_array($httpCode, [429, 502, 503, 504, 520, 521, 522, 523, 524], true);
        if ($transitorio && $intento < $maxIntentos) { sleep($intento * 3); continue; }
        break;
    }
    if ($err) throw new Exception("WooCommerce $method $path falló: $err");
    $data = json_decode($resp, true);
    if ($data === null && ($httpCode === 202 || $sgCaptcha !== '')) {
        $frag = mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string)$resp))), 0, 80);
        throw new Exception("WooCommerce $method $path respondió $httpCode con un desafío anti-bot de la tienda en vez de JSON ("
            . strlen((string)$resp) . " bytes" . ($sgCaptcha !== '' ? ", sg-captcha: $sgCaptcha" : '') . ($frag !== '' ? ", texto: $frag" : '') . ")");
    }
    if ($httpCode >= 400) throw new Exception("WooCommerce $method $path error $httpCode: " . ($data['message'] ?? $resp));
    // Una respuesta 2xx que no es JSON (cuerpo vacío, HTML de caché, página de
    // mantenimiento) NO es un éxito. Incidente 28/11/2026: la web devolvía HTTP 200
    // con 0 bytes; json_decode daba null, el índice quedaba truncado, las "altas"
    // se contaban como creadas sin existir y el panel mentía.
    if ($data === null) {
        throw new Exception("WooCommerce $method $path respondió $httpCode sin JSON válido (" . strlen((string)$resp) . " bytes)");
    }
    return $data;
}

// Sube un binario a la biblioteca de medios de WordPress (wp/v2/media) --
// distinto de woo_call: la API key de WooCommerce (wc/v3) NO sirve para esto,
// hace falta un WP Application Password (usuario real de WordPress). Devuelve
// el ID de medio de WordPress, para referenciar en `images: [{id: ...}]` del
// producto. Requirió desactivar el bloqueo de Application Passwords que
// Wordfence trae activado por defecto (decisión explícita de Mauricio,
// 07/09/2026, ver Wordfence -> Todas las opciones -> Protección contra
// ataques de fuerza bruta -> "Desactivar las contraseñas de aplicación").
function wp_upload_media($binario, $filename) {
    $ch = curl_init(WOO_STORE_URL . '/wp-json/wp/v2/media');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_USERPWD, WP_APP_USER . ':' . WP_APP_PASSWORD);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: image/jpeg',
        'Content-Disposition: attachment; filename="' . $filename . '"',
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $binario);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($err) throw new Exception("wp/v2/media falló: $err");
    $data = json_decode($resp, true);
    if ($httpCode >= 400 || empty($data['id'])) throw new Exception("wp/v2/media error $httpCode: " . ($data['message'] ?? $resp));
    return $data['id'];
}

// Redimensiona un binario de imagen al mismo pipeline que ya usa
// manager_fetch_foto (800x800, fondo blanco, JPEG 85%) pero devuelve el
// binario procesado en vez de guardarlo a un archivo -- reusable para subir
// directo a WooCommerce sin pasar por el filesystem de este servidor
// (Ferozo), que no es el mismo servidor que travelblue.com.ar (SiteGround).
function woo_procesar_imagen_bytes($binarioOriginal) {
    $src = @imagecreatefromstring($binarioOriginal);
    if (!$src) return null;
    $ow = imagesx($src); $oh = imagesy($src);
    $ratio = min(800 / $ow, 800 / $oh);
    $nw = intval($ow * $ratio); $nh = intval($oh * $ratio);
    $ox = intval((800 - $nw) / 2); $oy = intval((800 - $nh) / 2);
    $dst = imagecreatetruecolor(800, 800);
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefill($dst, 0, 0, $white);
    imagecopyresampled($dst, $src, $ox, $oy, 0, 0, $nw, $nh, $ow, $oh);
    ob_start();
    imagejpeg($dst, null, 85);
    $binarioProcesado = ob_get_clean();
    imagedestroy($src);
    imagedestroy($dst);
    return $binarioProcesado;
}

// Trae TODAS las fotos de un artículo desde Manager (no solo la principal --
// pedido explícito de Mauricio 07/09/2026), ya procesadas (800x800, fondo
// blanco), ordenadas por Orden. Nunca debe frenar la creación del producto
// por esto -- cualquier falla en una foto puntual se saltea, no aborta todo.
function manager_fetch_todas_fotos($token, $codigo) {
    try {
        $imgs = manager_call($token, '/Api/ECommerce/GetDTArticulosImagenes', [
            'DTRequest' => ['draw' => 1, 'order' => [], 'start' => 0, 'length' => 50],
            'DefinicionTablaFiltros' => false,
            'CalculaTotales' => false,
            'ListFilters' => manager_dict_filtros(['CodigoArticulo' => manager_filtro_texto($codigo)]),
        ]);
        usort($imgs, function ($a, $b) { return intval($a['Orden'] ?? 0) <=> intval($b['Orden'] ?? 0); });

        $binarios = [];
        foreach ($imgs as $img) {
            if (empty($img['PasoImagen'])) continue;
            try {
                $imgData = manager_call_raw($token, '/Api/Image/GetImage', ['ImageFullPath' => $img['PasoImagen']]);
                if (empty($imgData['ImageContent'])) continue;
                $procesado = woo_procesar_imagen_bytes(base64_decode($imgData['ImageContent']));
                if ($procesado) $binarios[] = $procesado;
            } catch (Exception $e) { /* se saltea esta foto puntual, sigue con las demas */ }
        }
        return $binarios;
    } catch (Exception $e) {
        return [];
    }
}

// GET /products?sku=... hace match EXACTO — devuelve tanto productos simples
// como VARIACIONES (modelos agrupados por color, ej. "Mochila XPERT" con
// padre de sku inventado "3XPERT" y variaciones reales "33050"/"33051") con
// el mismo shape relevante (regular_price/sale_price/stock_status/type/
// parent_id) — hallazgo real 07/09/2026, ver conocimiento/manager2max.md.
// Queda para casos puntuales (ej. probar un solo código) -- el diff completo
// usa woo_indexar_productos() en su lugar, mucho mas rapido (ver abajo).
function woo_find_by_sku($sku) {
    $productos = woo_call('GET', '/products', null, ['sku' => $sku]);
    return $productos[0] ?? null;
}

// Trae TODO el catálogo de WooCommerce en una sola pasada (paginado) y arma
// un mapa sku -> producto/variación, en vez de consultar articulo por
// articulo. Optimización pedida por Mauricio (07/09/2026): el preview hacia
// 163 consultas individuales (~2-3 min); esto lo baja a un puñado de
// llamadas (2 páginas de productos + 1 por cada producto variable para sus
// variaciones, ~20-25 llamadas en vez de 163 para el catálogo real de hoy).
function woo_indexar_productos() {
    // status=any: sin esto, GET /products excluye productos que no estan en
    // "publish" (ej. "pending" -- ni borrador ni publicado, un estado real
    // que tienen varios productos padre de modelos agrupados en esta tienda).
    //
    // Bug real de la API de WooCommerce encontrado 08/09/2026 (Mauricio lo
    // detecto comparando el resultado optimizado contra el que ya tenia
    // confirmado en el panel): para productos en estado "pending", el campo
    // `type` miente -- dice "simple" aunque el producto SI tenga variaciones
    // reales (confirmado con "Mochila SMITHFIELD": type=simple, pero
    // /products/{id}/variations devuelve 2 variaciones reales). Por eso NO
    // alcanza con mirar `type==='variable'` para decidir si hay que pedir
    // las variaciones -- para cualquier producto que no este 'publish' hay
    // que pedirlas igual, por las dudas (WooCommerce devuelve rapido un
    // array vacio para los que de verdad no tienen).
    //
    // Dos cambios del 01/12/2026 (la corrida automática cada 15 min no terminaba y la tienda
    // devolvía 502/SSL cortado):
    // 1) El índice guarda el RESUMEN (woo_producto_resumen), igual que el camino manual del
    //    admin. Antes guardaba el objeto completo y woo_diff_item lee `ean_meta`, que solo existe
    //    en el resumen: veía el EAN como "vacío" en cada artículo y mandaba un PUT por artículo
    //    en cada corrida.
    // 2) Las variaciones de cada producto se cachean en la base (woo_cache_variaciones), con la
    //    fecha de modificación del producto como llave y un vencimiento escalonado (2 a 4 h).
    //    Pasa de ~94 pedidos pesados a la tienda por corrida a los pocos que cambiaron.
    global $db;
    $indice = [];
    $hasta = '';
    $page = 1;
    while (true) {
        $lote = woo_call('GET', '/products', null, ['page' => $page, 'per_page' => 100, 'status' => 'any']);
        if (!$lote) break;
        foreach ($lote as $p) woo_indexar_agregar($db, $p, $indice, $hasta);
        if (count($lote) < 100) break;
        $page++;
    }
    $GLOBALS['woo_indice_hasta'] = $hasta; // lo lee woo_indice_para_cron para guardar el punto de corte
    return $indice;
}

// Agrega al índice un producto de la tienda (y sus variaciones, con caché) y va llevando la
// fecha de modificación más reciente vista (hora de la tienda, en GMT): es el punto de corte
// del índice incremental (woo_indice_para_cron).
function woo_indexar_agregar($db, $p, &$indice, &$hasta) {
    if (!empty($p['sku'])) $indice[$p['sku']] = woo_producto_resumen($p);
    $mod = (string)($p['date_modified_gmt'] ?? '');
    if ($mod > $hasta) $hasta = $mod;
    $puedeTenerVariaciones = ($p['type'] ?? '') === 'variable' || ($p['status'] ?? '') !== 'publish';
    if (!$puedeTenerVariaciones) return;
    $resumenes = $mod !== '' ? woo_cache_var_leer($db, $p['id'], $mod) : null;
    if ($resumenes === null) {
        $resumenes = [];
        $vpage = 1;
        while (true) {
            $variaciones = woo_call('GET', "/products/{$p['id']}/variations", null, ['page' => $vpage, 'per_page' => 100, 'status' => 'any']);
            if (!$variaciones) break;
            foreach ($variaciones as $v) {
                if (!empty($v['sku'])) $resumenes[$v['sku']] = woo_producto_resumen($v);
            }
            if (count($variaciones) < 100) break;
            $vpage++;
        }
        if ($mod !== '') woo_cache_var_guardar($db, $p['id'], $mod, $resumenes);
    }
    foreach ($resumenes as $sku => $r) $indice[$sku] = $r;
}

// ---- Índice incremental (cron minorista) ----------------------------------------------------
// En vez de bajar TODO el catálogo de la tienda en cada corrida (cada 15 min), el índice se
// guarda en la base (woo_indice_cache) y en cada corrida se le piden a la tienda solo los
// productos modificados desde el último punto de corte (modified_after). Una vez por hora
// (WOO_INDICE_COMPLETO_MIN) se rehace completo: red de seguridad para lo que el modificado-desde
// no ve (productos borrados, y variaciones editadas que no cambian la fecha del padre).
define('WOO_INDICE_COMPLETO_MIN', 60);

function woo_indice_cargar($db) {
    try {
        $r = $db->query("SELECT data, hasta, TIMESTAMPDIFF(MINUTE, completo, NOW()) AS edad FROM woo_indice_cache WHERE clave='productos'");
        $row = $r ? $r->fetch_assoc() : null;
        if (!$row) return null;
        $d = json_decode($row['data'], true);
        if (!is_array($d) || !isset($d['indice']) || !is_array($d['indice']) || !isset($d['categorias']) || !is_array($d['categorias'])) return null;
        return ['indice' => $d['indice'], 'categorias' => $d['categorias'], 'hasta' => (string)$row['hasta'], 'edad' => $row['edad'] === null ? null : (int)$row['edad']];
    } catch (Throwable $e) { return null; }
}

function woo_indice_guardar($db, $indice, $categorias, $hasta, $completo) {
    try {
        $json = json_encode(['indice' => $indice, 'categorias' => $categorias], JSON_UNESCAPED_UNICODE);
        if ($json === false) return;
        // solo el reindexado completo renueva la edad (columna completo)
        $st = $db->prepare("INSERT INTO woo_indice_cache (clave, data, hasta, completo) VALUES ('productos', ?, ?, NOW())
            ON DUPLICATE KEY UPDATE data=VALUES(data), hasta=VALUES(hasta), completo=" . ($completo ? 'NOW()' : 'completo'));
        $st->bind_param('ss', $json, $hasta);
        $st->execute();
    } catch (Throwable $e) { }
}

// Saca del índice un producto y todas sus variaciones (se vuelven a agregar con lo nuevo).
function woo_indice_quitar(&$indice, $id) {
    $id = (int)$id;
    foreach ($indice as $sku => $r) {
        if ((int)($r['id'] ?? 0) === $id || (int)($r['parent_id'] ?? 0) === $id) unset($indice[$sku]);
    }
}

// Después de aplicar cambios a la tienda, refleja esos mismos valores en el índice guardado.
// Sin esto, una variación cambiada (que puede no mover la fecha de su padre) seguiría figurando
// con el valor viejo y la sync volvería a mandar el mismo cambio en cada corrida hasta el
// reindexado completo. $aplicados: lista de ['id' => id de WooCommerce, 'cambios' => cambios de woo_diff_item].
function woo_indice_parchar($db, $aplicados) {
    if (!$aplicados) return;
    try {
        $c = woo_indice_cargar($db);
        if (!$c) return;
        $indice = $c['indice'];
        $mapa = ['meta_ean' => 'ean_meta']; // el resto de los campos se llaman igual en el resumen
        foreach ($aplicados as $a) {
            foreach ($indice as $sku => $r) {
                if ((int)($r['id'] ?? 0) !== (int)$a['id']) continue;
                foreach ($a['cambios'] as $campo => $vals) $indice[$sku][$mapa[$campo] ?? $campo] = $vals['despues'];
            }
        }
        woo_indice_guardar($db, $indice, $c['categorias'], $c['hasta'], false);
    } catch (Throwable $e) { }
}

// Devuelve [indice, categorias] para el cron. $forzarCompleto = rehacer todo ahora.
function woo_indice_para_cron($db, $forzarCompleto = false) {
    $c = woo_indice_cargar($db);
    $completo = $forzarCompleto || !$c || $c['edad'] === null || $c['edad'] >= WOO_INDICE_COMPLETO_MIN || $c['hasta'] === '';
    if ($completo) {
        $categorias = woo_list_categories();
        $indice = woo_indexar_productos();
        $hasta = (string)($GLOBALS['woo_indice_hasta'] ?? '');
        woo_indice_guardar($db, $indice, $categorias, $hasta, true);
        $GLOBALS['woo_estado']['indice'] = 'completo (' . count($indice) . ' códigos)';
        return [$indice, $categorias];
    }
    $indice = $c['indice'];
    $hasta = $c['hasta'];
    // 2 min de margen hacia atrás: por si el reloj o el redondeo de la tienda dejan algo en el borde.
    $desde = gmdate('Y-m-d\TH:i:s', strtotime($hasta . ' UTC') - 120);
    $recibidos = 0;
    $page = 1;
    while (true) {
        $lote = woo_call('GET', '/products', null, ['page' => $page, 'per_page' => 100, 'status' => 'any', 'modified_after' => $desde, 'dates_are_gmt' => 'true']);
        if (!$lote) break;
        foreach ($lote as $p) {
            woo_indice_quitar($indice, $p['id']);
            woo_indexar_agregar($db, $p, $indice, $hasta);
            $recibidos++;
        }
        if (count($lote) < 100) break;
        $page++;
    }
    woo_indice_guardar($db, $indice, $c['categorias'], $hasta, false);
    $GLOBALS['woo_estado']['indice'] = 'incremental (' . $recibidos . ' modificados de ' . count($indice) . ' códigos)';
    return [$indice, $c['categorias']];
}

// Caché de variaciones por producto padre (ver woo_indexar_productos). Nunca rompe la sync:
// si la base falla, simplemente no hay caché y se consulta la tienda como antes.
function woo_cache_var_leer($db, $parentId, $mod) {
    try {
        $id = intval($parentId);
        $st = $db->prepare("SELECT data FROM woo_cache_variaciones WHERE parent_id=? AND mod_gmt=? AND vence > NOW()");
        $st->bind_param('is', $id, $mod);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        if (!$row) return null;
        $d = json_decode($row['data'], true);
        return is_array($d) ? $d : null;
    } catch (Throwable $e) { return null; }
}

function woo_cache_var_guardar($db, $parentId, $mod, $resumenes) {
    try {
        $id = intval($parentId);
        $json = json_encode($resumenes, JSON_UNESCAPED_UNICODE);
        $min = random_int(120, 240); // escalonado: que no venzan todos juntos y vuelvan a pegar 94 pedidos de golpe
        $st = $db->prepare("REPLACE INTO woo_cache_variaciones (parent_id, mod_gmt, data, vence) VALUES (?,?,?, DATE_ADD(NOW(), INTERVAL $min MINUTE))");
        $st->bind_param('iss', $id, $mod, $json);
        $st->execute();
    } catch (Throwable $e) { }
}

function woo_cache_var_borrar($db, $parentId) {
    try {
        $id = intval($parentId);
        $st = $db->prepare("DELETE FROM woo_cache_variaciones WHERE parent_id=?");
        $st->bind_param('i', $id);
        $st->execute();
    } catch (Throwable $e) { }
}

// Solo los campos que realmente usa woo_diff_item -- para mandar el indice
// al frontend (preview con progreso, ver woo_indexar_paso1/woo_indexar_
// variaciones_lote mas abajo) sin arrastrar todo el objeto completo de
// WooCommerce (descripcion, imagenes, atributos, etc.), que pesa mucho mas
// de lo necesario para esto.
function woo_meta_valor($p, $key) {
    foreach ($p['meta_data'] ?? [] as $m) {
        if (($m['key'] ?? '') === $key) return $m['value'];
    }
    return '';
}

function woo_producto_resumen($p) {
    return [
        'id' => $p['id'], 'type' => $p['type'] ?? '', 'parent_id' => $p['parent_id'] ?? null,
        'name' => $p['name'] ?? '', 'regular_price' => $p['regular_price'] ?? '',
        'sale_price' => $p['sale_price'] ?? '', 'stock_status' => $p['stock_status'] ?? '',
        'status' => $p['status'] ?? '', 'global_unique_id' => $p['global_unique_id'] ?? '',
        // meta custom "ean" -- distinto del campo nativo global_unique_id de
        // arriba. Lo usa el plugin Google Listings & Ads (feed de Google
        // Shopping, ver meta _wc_gla_visibility en el mismo producto) --
        // encontrado 08/09/2026, Mauricio via el plugin de bulk edit.
        'ean_meta' => woo_meta_valor($p, 'ean'),
    ];
}

function woo_update_product($id, $payload) { return woo_call('PUT', "/products/$id", $payload); }
function woo_update_variation($parentId, $variationId, $payload) { return woo_call('PUT', "/products/$parentId/variations/$variationId", $payload); }
function woo_create_product($payload) {
    $r = woo_call('POST', '/products', $payload);
    // Solo es un alta si WooCommerce devuelve el producto con su id.
    if (!is_array($r) || empty($r['id'])) throw new Exception('WooCommerce POST /products no devolvió el producto creado');
    return $r;
}
function woo_list_categories() {
    $categorias = [];
    $page = 1;
    while (true) {
        $lote = woo_call('GET', '/products/categories', null, ['page' => $page, 'per_page' => 100]);
        if (!$lote) break;
        $categorias = array_merge($categorias, $lote);
        if (count($lote) < 100) break; // última página: no hace falta pedir una vacía
        $page++;
    }
    return $categorias;
}
function woo_create_category($nombre) { return woo_call('POST', '/products/categories', ['name' => $nombre]); }

// Categorías reales confirmadas contra travelblue.com.ar (07/09/2026): a
// diferencia del mayorista (que renombra Equipajes -> "VALIJAS"), acá la
// tienda YA usa "Equipajes" tal cual — no renombrar.
function woo_categoria($rubro) {
    $rubro = strtoupper(trim($rubro));
    if ($rubro === 'MOCHILAS') return 'Mochilas';
    if ($rubro === 'EQUIPAJES') return 'Equipajes';
    return 'Accesorios';
}

function woo_es_vendible($rubro) {
    return !in_array(strtoupper(trim($rubro)), WOO_RUBROS_EXCLUIDOS, true);
}

// Si el producto tiene sale_price activo, recalcula el precio promocional
// manteniendo el MISMO % de descuento al cambiar el regular_price — pedido
// explícito de Mauricio (07/09/2026), sin esto un producto en oferta quedaba
// con el precio rebajado viejo (% de descuento roto) al actualizar el precio.
function woo_recalcular_precio_promocional($regularActual, $saleActual, $regularNuevo) {
    if (empty($saleActual)) return null;
    $regularActual = floatval($regularActual);
    $saleActual = floatval($saleActual);
    if ($regularActual <= 0) return null;
    $descuento = 1 - ($saleActual / $regularActual);
    return (string) round(floatval($regularNuevo) * (1 - $descuento));
}

// Trae todos los artículos vendibles de Travel Blue con precio Público
// General, ya limpios/categorizados — 2 llamadas a Manager en total (todos
// los artículos de la marca + todos los precios de la lista para esa marca),
// mismo patrón eficiente que ya usa manager_fetch_marca (nada de consultar
// precio artículo por artículo).
function woo_fetch_travelblue_odoo() {
    $items = [];
    foreach (odoo_fetch_marca(WOO_MARCA) as $a) {
        if (!woo_es_vendible($a['rubro_manager'] ?? '')) continue;
        $items[$a['codigo']] = [
            'codigo' => $a['codigo'],
            'descripcion' => $a['descripcion'],
            'categoria' => woo_categoria($a['rubro_manager'] ?? ''),
            'stock_status' => $a['estado'] === 'DISPONIBLE' ? 'instock' : 'outofstock',
            'codigo_barras' => $a['codigo_barras'] ?? '',
            // Público General (lista 5 de Odoo sin IVA x 1,21), redondeado a peso entero como con Manager
            'precio' => $a['pvp'] !== null ? (string) round($a['pvp']) : null,
        ];
    }
    return array_values($items);
}

function woo_fetch_travelblue($ctx) {
    if ($ctx['fuente'] === 'odoo') return woo_fetch_travelblue_odoo();
    $token = $ctx['token'];
    $articulos = manager_call($token, '/Api/articulo/GetDTArticulos', [
        'DTRequest' => ['draw' => 1, 'order' => [], 'start' => 0, 'length' => 5000],
        'DefinicionTablaFiltros' => false,
        'CalculaTotales' => false,
        'ListFilters' => manager_dict_filtros(['Marca' => manager_filtro_texto(WOO_MARCA)]),
    ]);

    $items = [];
    foreach ($articulos as $a) {
        $codigo = trim($a['CodigoArticulo'] ?? '');
        if ($codigo === '') continue;
        if (!woo_es_vendible($a['Rubro'] ?? '')) continue;
        $items[$codigo] = [
            'codigo' => $codigo,
            'descripcion' => manager_limpiar_descripcion($a['Descripcion'] ?? '', WOO_MARCA),
            'categoria' => woo_categoria($a['Rubro'] ?? ''),
            'stock_status' => !empty($a['Sube']) ? 'instock' : 'outofstock',
            // CodigoAuxiliar = EAN/codigo de barras (ver conocimiento/manager2max.md
            // en el vault) -> campo nativo de WooCommerce global_unique_id
            // (GTIN/UPC/EAN/ISBN, agregado en WC 8.x). Pedido de Mauricio 08/09/2026.
            'codigo_barras' => trim($a['CodigoAuxiliar'] ?? ''),
            'precio' => null,
        ];
    }

    $precios = manager_call($token, '/Api/articulo/GetDTArticulosPrecioExistencia', [
        'DTRequest' => ['draw' => 1, 'order' => [], 'start' => 0, 'length' => 5000],
        'DefinicionTablaFiltros' => false,
        'CalculaTotales' => false,
        'ListFilters' => manager_dict_filtros([
            'IDListaPrecio' => manager_filtro_numero(WOO_LISTA_PRECIO),
            'IDDeposito' => manager_filtro_numero(0),
            'IDCliente' => manager_filtro_numero(0),
            'IDProveedor' => manager_filtro_numero(0),
            'IDMonedaComprobante' => manager_filtro_numero(1),
            'FactorCotizacionMonCompMonLP' => manager_filtro_numero(1.0),
            'Marca' => manager_filtro_texto(WOO_MARCA),
        ]),
    ]);
    foreach ($precios as $p) {
        $codigo = trim($p['CodigoArticulo'] ?? '');
        if (isset($items[$codigo]) && isset($p['PrecioFinalLP'])) {
            $items[$codigo]['precio'] = (string) round(floatval($p['PrecioFinalLP']));
        }
    }

    return array_values($items);
}

// Bug real de datos encontrado 08/09/2026 (Mauricio aplico un cambio de
// precio real, no dio error, pero el precio no cambio de verdad): algunos
// productos VARIABLE en esta tienda ademas tienen su propio SKU (igual al
// CodigoArticulo de Manager, ej. "8232") aparte del de sus variaciones
// reales por color ("8232-PUR"/"8232-GRE"/"8232-BLU") -- entonces
// woo_find_by_sku/el indice matchea el PADRE, pero WooCommerce ignora
// regular_price en un producto padre variable (el precio real vive en cada
// variacion). Esta funcion detecta ese caso y devuelve las variaciones
// reales (buscadas en el indice completo por parent_id) para actualizar
// esas en vez del padre inerte. Si el producto encontrado no es variable,
// o es variable pero no se le encuentran hijos reales (no deberia pasar,
// defensivo), devuelve el producto tal cual.
function woo_variantes_reales($producto, $indiceWoo) {
    if (($producto['type'] ?? '') !== 'variable') return [$producto];
    $hijos = array_values(array_filter($indiceWoo, function ($p) use ($producto) {
        return ($p['parent_id'] ?? null) === $producto['id'];
    }));
    return $hijos ?: [$producto];
}

// Decide que pasa con UN articulo ya transformado ($it, salido de
// woo_fetch_travelblue) contra su producto real de WooCommerce (ya
// resuelto via woo_find_by_sku, o null si no existe). Extraido de
// woo_sync_diff para poder reusarlo tanto en la corrida completa de una
// sola vez (woo_sync_diff, usada por apply/cron) como en el preview por
// tandas con progreso (woo_sync_diff_lote, ver mas abajo) sin duplicar la
// logica de comparacion.
function woo_diff_item($it, $producto, $categoriasWoo) {
    if ($producto === null) {
        $idCategoria = null;
        foreach ($categoriasWoo as $c) {
            if (strcasecmp(trim($c['name']), $it['categoria']) === 0) { $idCategoria = $c['id']; break; }
        }
        return ['tipo' => 'nuevo', 'data' => array_merge($it, ['id_categoria' => $idCategoria])];
    }

    $esVariacion = ($producto['type'] ?? '') === 'variation';
    $cambios = [];

    if ($it['precio'] !== null) {
        $precioActual = $producto['regular_price'] ?? '';
        if ($precioActual === '' || abs(floatval($precioActual) - floatval($it['precio'])) >= 1) {
            $cambios['regular_price'] = ['antes' => $precioActual, 'despues' => $it['precio']];
            $salePromo = woo_recalcular_precio_promocional($precioActual, $producto['sale_price'] ?? null, $it['precio']);
            if ($salePromo !== null) {
                $cambios['sale_price'] = ['antes' => $producto['sale_price'], 'despues' => $salePromo];
            }
        }
    }

    // EAN/codigo de barras (CodigoAuxiliar de Manager) -- esta tienda lo
    // guarda en DOS lugares distintos: el campo nativo global_unique_id, y
    // un meta_data custom "ean" que usa el plugin de Google Listings & Ads
    // para el feed de Google Shopping. "meta_ean" es un campo marcador -- se
    // traduce a la estructura real meta_data:[{key,value}] recien al armar
    // el payload (ver mas abajo y woo_sync_aplicar). Solo si Manager trae un
    // valor -- nunca borra un EAN ya cargado en WooCommerce solo porque
    // Manager no tiene ese dato.
    //
    // global_unique_id SOLO en productos/variaciones simples (sin
    // hermanos de color) -- WooCommerce exige que sea UNICO, y Manager no
    // diferencia EAN por color (las 3 variantes de un mismo articulo
    // comparten el mismo CodigoAuxiliar). Escribirlo en mas de una
    // variacion del mismo modelo choca con esa validacion ("GTIN, UPC, EAN
    // o ISBN no válidos o duplicados", error real encontrado 08/09/2026).
    // El meta "ean" no tiene esa restriccion, se sincroniza siempre.
    if ($it['codigo_barras'] !== '') {
        if (!$esVariacion && ($producto['global_unique_id'] ?? '') !== $it['codigo_barras']) {
            $cambios['global_unique_id'] = ['antes' => $producto['global_unique_id'] ?? '', 'despues' => $it['codigo_barras']];
        }
        if (($producto['ean_meta'] ?? '') !== $it['codigo_barras']) {
            $cambios['meta_ean'] = ['antes' => $producto['ean_meta'] ?? '', 'despues' => $it['codigo_barras']];
        }
    }

    if (($producto['stock_status'] ?? '') !== $it['stock_status']) {
        $cambios['stock_status'] = ['antes' => $producto['stock_status'] ?? '', 'despues' => $it['stock_status']];
    }

    // Sube=0 en Manager -> el producto pasa a "pending" (fuera de venta,
    // pero no borrado ni despublicado del todo); Sube=1 -> vuelve a
    // "publish". Pedido explícito de Mauricio (08/09/2026) -- de hecho
    // explica el bug de "pending" que se encontró hoy: ya habia productos
    // en ese estado por este mismo motivo, aplicado a mano hasta ahora.
    // Nunca se toca un "draft" (alta nueva sin revisar todavia por Mauricio)
    // ni se aplica a variaciones (el estado se maneja a nivel del producto
    // padre, no por variacion individual -- fuera de alcance de este cambio).
    if (!$esVariacion && ($producto['status'] ?? '') !== 'draft') {
        $statusDeseado = $it['stock_status'] === 'outofstock' ? 'pending' : 'publish';
        if (($producto['status'] ?? '') !== $statusDeseado) {
            $cambios['status'] = ['antes' => $producto['status'] ?? '', 'despues' => $statusDeseado];
        }
    }

    if (!$cambios) return ['tipo' => 'sin_cambios', 'data' => ['codigo' => $it['codigo']]];

    return ['tipo' => 'actualiza', 'data' => [
        'codigo' => $it['codigo'], 'nombre' => $producto['name'] ?? '',
        'es_variacion' => $esVariacion, 'id' => $producto['id'], 'parent_id' => $producto['parent_id'] ?? null,
        'cambios' => $cambios,
    ]];
}

// Recorre los articulos de Manager ya transformados contra un indice de
// WooCommerce ya armado y arma el diff completo -- compartido entre
// woo_sync_diff (indice armado del lado del servidor) y woo_sync_diff_indexado
// (indice armado del lado del cliente, ver ese caso en el switch). Por cada
// match, se expande a woo_variantes_reales() antes de comparar -- un mismo
// CodigoArticulo de Manager puede terminar generando mas de una fila de
// "actualiza" si el producto encontrado es un padre variable con variaciones
// reales (ver docstring de woo_variantes_reales).
function woo_calcular_diff($items, $indiceWoo, $categoriasWoo) {
    $actualiza = []; $nuevos = []; $sinCambios = [];
    foreach ($items as $it) {
        $encontrado = $indiceWoo[$it['codigo']] ?? null;
        if ($encontrado === null) {
            $nuevos[] = woo_diff_item($it, null, $categoriasWoo)['data'];
            continue;
        }
        foreach (woo_variantes_reales($encontrado, $indiceWoo) as $target) {
            $r = woo_diff_item($it, $target, $categoriasWoo);
            if ($r['tipo'] === 'actualiza') $actualiza[] = $r['data'];
            else $sinCambios[] = $r['data'];
        }
    }
    return ['actualiza' => $actualiza, 'nuevos' => $nuevos, 'sin_cambios' => $sinCambios];
}

// Compara Travel Blue (Manager) contra WooCommerce — indexa TODO el catálogo
// de WooCommerce de una sola pasada (woo_indexar_productos, ~90-100 llamadas
// para el catálogo real de hoy) en vez de consultar articulo por articulo
// (~160 llamadas, como se hacía antes de la optimización del 07/09/2026)
// y despues compara todo en memoria, sin mas llamadas de red.
function woo_sync_diff($ctx, $incremental = false) {
    $items = woo_fetch_travelblue($ctx);
    if ($incremental) {
        // Cron: índice guardado + solo lo modificado en la tienda (ver woo_indice_para_cron).
        global $db;
        list($indiceWoo, $categoriasWoo) = woo_indice_para_cron($db, !empty($_GET['completo']));
    } else {
        $categoriasWoo = woo_list_categories();
        $indiceWoo = woo_indexar_productos();
    }
    return woo_calcular_diff($items, $indiceWoo, $categoriasWoo);
}

// Aplica un diff ya calculado. SIN cola de "pendientes" a diferencia del sync
// de Manager: una alta en WooCommerce nace SIEMPRE como borrador invisible
// (status=draft), así que la revisión humana ya está garantizada por eso — no
// hace falta una aprobación aparte. Por eso solo hay 2 modos (manual/automático,
// confirmado con Mauricio 07/09/2026), no 3.
function woo_sync_aplicar($db, $diff, $modo, $runId, $ctx) {
    $actualizados = 0; $nuevosCreados = 0; $errores = []; $altas = []; $aplicados = [];

    foreach ($diff['actualiza'] as $it) {
        $payload = [];
        foreach ($it['cambios'] as $campo => $vals) {
            // "meta_ean" es un marcador (ver woo_diff_item) -- WooCommerce
            // no acepta ese nombre de campo directo, hay que traducirlo a
            // meta_data:[{key,value}].
            if ($campo === 'meta_ean') {
                $payload['meta_data'][] = ['key' => 'ean', 'value' => $vals['despues']];
            } else {
                $payload[$campo] = $vals['despues'];
            }
        }
        try {
            if ($it['es_variacion']) {
                woo_update_variation($it['parent_id'], $it['id'], $payload);
            } else {
                woo_update_product($it['id'], $payload);
            }
            $actualizados++;
            $aplicados[] = ['id' => $it['id'], 'cambios' => $it['cambios']];
            woo_cache_var_borrar($db, $it['parent_id'] ?: $it['id']); // lo que acabamos de cambiar ya no es el de la caché
            sync_registrar_cambio($db, $runId, 'minorista', $it['codigo'], $it['nombre'] ?? '', 'actualizado', sync_detalle_woo($it['cambios']));
        } catch (Exception $e) {
            $errores[] = ['codigo' => $it['codigo'], 'motivo' => $e->getMessage()];
        }
    }

    woo_indice_parchar($db, $aplicados); // el índice guardado del cron refleja lo que se acaba de cambiar

    foreach ($diff['nuevos'] as $it) {
        $idCategoria = $it['id_categoria'];
        if ($idCategoria === null) {
            try { $idCategoria = woo_create_category($it['categoria'])['id']; } catch (Exception $e) { /* sigue sin categoría si falla */ }
        }
        $descripcionHtml = '<h3>Detalles</h3><p>' . htmlspecialchars($it['descripcion']) . '</p><h3>Características</h3><p>(completar antes de publicar)</p>';
        $payload = [
            'name' => $it['descripcion'] ?: $it['codigo'],
            'sku' => $it['codigo'],
            'type' => 'simple',
            'status' => 'draft', // nunca publicar automático
            'description' => $descripcionHtml,
            'stock_status' => $it['stock_status'],
            'manage_stock' => false,
        ];
        if ($it['precio'] !== null) $payload['regular_price'] = $it['precio'];
        if ($idCategoria !== null) $payload['categories'] = [['id' => $idCategoria]];
        if ($it['codigo_barras'] !== '') {
            $payload['global_unique_id'] = $it['codigo_barras'];
            $payload['meta_data'][] = ['key' => 'ean', 'value' => $it['codigo_barras']];
        }

        // Sube TODAS las fotos del artículo (no solo la principal, pedido de
        // Mauricio 07/09/2026) a la biblioteca de medios de WordPress antes de
        // crear el producto, para poder referenciarlas por ID. Una foto que
        // falla no frena el alta -- se crea igual con las que sí subieron.
        $fotos = sync_fetch_todas_fotos($ctx, $it['codigo']);
        $imagenes = [];
        foreach ($fotos as $i => $binario) {
            try {
                $mediaId = wp_upload_media($binario, $it['codigo'] . '_' . ($i + 1) . '.jpg');
                $imagenes[] = ['id' => $mediaId, 'position' => $i];
            } catch (Exception $e) { /* se saltea esta foto puntual, sigue con las demas */ }
        }
        if ($imagenes) $payload['images'] = $imagenes;

        try {
            woo_create_product($payload);
            $nuevosCreados++;
            $altas[] = ['codigo' => $it['codigo'], 'nombre' => $it['descripcion'], 'fotos' => count($imagenes)];
            sync_registrar_cambio($db, $runId, 'minorista', $it['codigo'], $it['descripcion'], 'nuevo', 'alta como borrador · ' . ($it['precio'] !== null ? sync_fmt_num($it['precio']) : 'sin precio') . ' · ' . count($imagenes) . ' foto(s)');
        } catch (Exception $e) {
            $errores[] = ['codigo' => $it['codigo'], 'motivo' => $e->getMessage()];
        }
    }

    $ok = empty($errores) ? 1 : 0;
    $mensaje = empty($errores) ? null : json_encode($errores, JSON_UNESCAPED_UNICODE);
    $log = $db->prepare("INSERT INTO woo_sync_log (run_id, ok, mensaje, actualizados, nuevos) VALUES (?,?,?,?,?)");
    $log->bind_param('sisii', $runId, $ok, $mensaje, $actualizados, $nuevosCreados);
    $log->execute();

    return ['actualizados' => $actualizados, 'nuevos_creados' => $nuevosCreados, 'errores' => $errores, 'altas' => $altas];
}

// Aviso por WhatsApp de los artículos que la sync minorista acaba de crear como borrador.
// Se usa solo desde el cron (en el panel manual la persona ya ve el resultado). Nunca tira abajo al que llama.
function alerta_altas_minorista($altas) {
    try {
        if (!$altas) return;
        $n = count($altas);
        $lineas = [];
        foreach (array_slice($altas, 0, 10) as $a) {
            $f = intval($a['fotos']);
            $lineas[] = '• ' . $a['codigo'] . ' ' . mb_substr((string)$a['nombre'], 0, 50) . ($f === 0 ? ' (sin fotos)' : " ($f foto" . ($f === 1 ? '' : 's') . ')');
        }
        if ($n > 10) $lineas[] = '… y ' . ($n - 10) . ' más';
        wa_notificar("🆕 Travel Blue minorista — $n artículo" . ($n === 1 ? '' : 's') . ' nuevo' . ($n === 1 ? '' : 's') . " en borrador:\n" . implode("\n", $lineas) . "\nRevisalos y publicalos en travelblue.com.ar/wp-admin → Productos → Borradores.");
    } catch (Throwable $e) { }
}

function setupDB($db) {
    $db->query("CREATE TABLE IF NOT EXISTS categorias (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(100) NOT NULL UNIQUE,
        orden INT DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS productos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        codigo VARCHAR(50) NOT NULL UNIQUE,
        descripcion VARCHAR(255) NOT NULL,
        categoria VARCHAR(100) NOT NULL,
        precio_mayorista DECIMAL(12,2) NOT NULL DEFAULT 0,
        pvp DECIMAL(12,2) DEFAULT NULL,
        foto VARCHAR(500) DEFAULT NULL,
        estado ENUM('DISPONIBLE','AGOTADO') NOT NULL DEFAULT 'DISPONIBLE',
        orden INT DEFAULT 0,
        multiplo INT DEFAULT 1,
        mostrar TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $colCheck = $db->query("SHOW COLUMNS FROM productos LIKE 'multiplo'");
    if ($colCheck && $colCheck->num_rows === 0) {
        $db->query("ALTER TABLE productos ADD COLUMN multiplo INT DEFAULT 1");
    }

    $colCheck = $db->query("SHOW COLUMNS FROM productos LIKE 'codigo_barras'");
    if ($colCheck && $colCheck->num_rows === 0) {
        $db->query("ALTER TABLE productos ADD COLUMN codigo_barras VARCHAR(50) DEFAULT NULL");
        $db->query("ALTER TABLE productos ADD INDEX idx_codigo_barras (codigo_barras)");
    }

    $colCheck = $db->query("SHOW COLUMNS FROM productos LIKE 'mostrar'");
    if ($colCheck && $colCheck->num_rows === 0) {
        $db->query("ALTER TABLE productos ADD COLUMN mostrar TINYINT(1) NOT NULL DEFAULT 1");
    }

    $db->query("CREATE TABLE IF NOT EXISTS import_snapshots (
        id INT AUTO_INCREMENT PRIMARY KEY,
        import_id VARCHAR(50) NOT NULL,
        codigo VARCHAR(50) NOT NULL,
        accion ENUM('updated','inserted') NOT NULL,
        datos_anteriores TEXT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_import_id (import_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS config (
        clave VARCHAR(50) PRIMARY KEY,
        valor VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS colores (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(100) NOT NULL UNIQUE,
        hex VARCHAR(7) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS producto_colores (
        producto_id INT NOT NULL,
        color_id INT NOT NULL,
        PRIMARY KEY (producto_id, color_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("INSERT IGNORE INTO config (clave, valor) VALUES ('whatsapp', '5493535697188')");

    $db->query("CREATE TABLE IF NOT EXISTS transportes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(100) NOT NULL UNIQUE,
        orden INT DEFAULT 0,
        activo TINYINT DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS clientes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        telefono VARCHAR(20) NOT NULL UNIQUE,
        nombre VARCHAR(255) NOT NULL,
        cuit_dni VARCHAR(20) DEFAULT NULL,
        email VARCHAR(255) DEFAULT NULL,
        domicilio VARCHAR(255) DEFAULT NULL,
        localidad VARCHAR(100) DEFAULT NULL,
        cp VARCHAR(10) DEFAULT NULL,
        provincia VARCHAR(100) DEFAULT NULL,
        transporte VARCHAR(100) DEFAULT NULL,
        notas TEXT DEFAULT NULL,
        eliminado TINYINT DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS pedidos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        cliente_id INT NOT NULL,
        estado ENUM('PENDIENTE','EN_PREPARACION','FACTURADO','ENVIADO','ELIMINADO') NOT NULL DEFAULT 'PENDIENTE',
        total DECIMAL(12,2) NOT NULL DEFAULT 0,
        observaciones TEXT DEFAULT NULL,
        facturas VARCHAR(500) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Agregar columna eliminado en clientes si no existe
    $colCheck = $db->query("SHOW COLUMNS FROM clientes LIKE 'eliminado'");
    if ($colCheck && $colCheck->num_rows === 0) $db->query("ALTER TABLE clientes ADD COLUMN eliminado TINYINT DEFAULT 0");
    // Agregar ELIMINADO al ENUM de pedidos si no existe
    $db->query("ALTER TABLE pedidos MODIFY COLUMN estado ENUM('PENDIENTE','EN_PREPARACION','FACTURADO','ENVIADO','ELIMINADO') NOT NULL DEFAULT 'PENDIENTE'");

    $db->query("CREATE TABLE IF NOT EXISTS pedido_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        pedido_id INT NOT NULL,
        codigo VARCHAR(50) NOT NULL,
        descripcion VARCHAR(255) NOT NULL,
        cantidad INT NOT NULL DEFAULT 1,
        precio_unitario DECIMAL(12,2) NOT NULL DEFAULT 0,
        subtotal DECIMAL(12,2) NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS pedido_estados (
        id INT AUTO_INCREMENT PRIMARY KEY,
        pedido_id INT NOT NULL,
        estado VARCHAR(50) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // ── Sync con Manager2Max ─────────────────────────────────────────────
    $db->query("INSERT IGNORE INTO config (clave, valor) VALUES ('manager_sync_mode', 'manual')");

    $db->query("CREATE TABLE IF NOT EXISTS manager_sync_pendientes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        codigo VARCHAR(50) NOT NULL,
        descripcion VARCHAR(255),
        categoria VARCHAR(100),
        precio_mayorista DECIMAL(10,2),
        pvp DECIMAL(10,2),
        estado VARCHAR(20),
        codigo_barras VARCHAR(50),
        marca_manager VARCHAR(100),
        rubro_manager VARCHAR(100),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Productos que se borraron o rechazaron a mano: el sync no los vuelve a crear.
    // Se sacan de acá si se cargan de nuevo a mano o por Excel.
    $db->query("CREATE TABLE IF NOT EXISTS sync_descartados (
        codigo VARCHAR(50) PRIMARY KEY,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->query("CREATE TABLE IF NOT EXISTS manager_sync_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        run_id VARCHAR(50) NOT NULL,
        marca VARCHAR(50) NOT NULL,
        ok TINYINT NOT NULL,
        mensaje VARCHAR(255),
        actualizados INT DEFAULT 0,
        nuevos INT DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_run_id (run_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Historial de lo que cambió cada sync (mayorista y minorista), visible en Configuración → Sincronización
    $db->query("CREATE TABLE IF NOT EXISTS sync_cambios (
        id INT AUTO_INCREMENT PRIMARY KEY,
        run_id VARCHAR(50),
        origen VARCHAR(12) NOT NULL,
        codigo VARCHAR(50) NOT NULL,
        descripcion VARCHAR(255),
        accion VARCHAR(12) NOT NULL,
        detalle VARCHAR(500),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_created (created_at),
        INDEX idx_run (run_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // ── Sync minorista con WooCommerce (travelblue.com.ar) ───────────────
    $db->query("INSERT IGNORE INTO config (clave, valor) VALUES ('woo_sync_mode', 'manual')");

    $db->query("CREATE TABLE IF NOT EXISTS woo_sync_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        run_id VARCHAR(50) NOT NULL,
        ok TINYINT NOT NULL,
        mensaje TEXT,
        actualizados INT DEFAULT 0,
        nuevos INT DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_run_id (run_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Caché de variaciones de WooCommerce por producto padre (ver woo_indexar_productos).
    $db->query("CREATE TABLE IF NOT EXISTS woo_cache_variaciones (
        parent_id INT NOT NULL PRIMARY KEY,
        mod_gmt VARCHAR(32) NOT NULL,
        data MEDIUMTEXT NOT NULL,
        vence DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Índice de la tienda guardado para el cron minorista incremental (ver woo_indice_para_cron).
    $db->query("CREATE TABLE IF NOT EXISTS woo_indice_cache (
        clave VARCHAR(20) NOT NULL PRIMARY KEY,
        data LONGTEXT NOT NULL,
        hasta VARCHAR(32) NOT NULL DEFAULT '',
        completo DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function normalizarTel($tel) {
    // Eliminar todo excepto dígitos
    $tel = preg_replace('/[^0-9]/', '', $tel);
    // Quitar prefijo 54 si ya está
    if (substr($tel, 0, 2) === '54') $tel = substr($tel, 2);
    // Quitar 0 inicial (característica con 0)
    if (substr($tel, 0, 1) === '0') $tel = substr($tel, 1);
    // Quitar 15 después de la característica (3 dígitos)
    if (strlen($tel) > 10 && substr($tel, 3, 2) === '15') $tel = substr($tel, 0, 3) . substr($tel, 5);
    // Guardar siempre con prefijo 54
    return '54' . $tel;
}

$action = $_GET['action'] ?? '';
$db = getDB();
setupDB($db);

switch ($action) {

    case 'productos':
        $cat     = $_GET['categoria'] ?? '';
        $q       = $_GET['q'] ?? '';
        $barcode = $_GET['barcode'] ?? '';
        $body    = $_SERVER['REQUEST_METHOD'] === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
        $isAdmin = isAdminAuth($body);
        $sql = "SELECT p.*, COALESCE(c.orden, 0) as cat_orden FROM productos p LEFT JOIN categorias c ON p.categoria = c.nombre WHERE 1=1";
        $params = []; $types = '';
        if (!$isAdmin) { $sql .= " AND p.mostrar = 1"; }
        if ($cat)     { $sql .= " AND p.categoria = ?"; $params[] = $cat; $types .= 's'; }
        if ($barcode) { $sql .= " AND p.codigo_barras = ?"; $params[] = $barcode; $types .= 's'; }
        elseif ($q)   { $sql .= " AND (p.descripcion LIKE ? OR p.codigo LIKE ? OR p.codigo_barras LIKE ?)"; $like = "%$q%"; $params[] = $like; $params[] = $like; $params[] = $like; $types .= 'sss'; }
        $sql .= " ORDER BY COALESCE(c.orden, 0), p.orden, p.codigo";
        $stmt = $db->prepare($sql);
        if ($params) $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $productos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        // Agregar colores a cada producto
        foreach ($productos as &$prod) {
            $cstmt = $db->prepare("SELECT c.id, c.nombre, c.hex FROM colores c JOIN producto_colores pc ON c.id = pc.color_id WHERE pc.producto_id = ? ORDER BY c.nombre");
            $cstmt->bind_param('i', $prod['id']);
            $cstmt->execute();
            $prod['colores'] = $cstmt->get_result()->fetch_all(MYSQLI_ASSOC);
            // Solo le sirve al filtro "con/sin foto" del admin — no hace falta
            // pagar el file_exists() en cada visita anónima al catálogo público.
            if ($isAdmin) {
                $prod['tiene_foto'] = producto_tiene_foto($prod['codigo'], $prod['foto']) ? 1 : 0;
            }
        }
        echo json_encode($productos);
        break;

    case 'check_codigo':
        $codigo = $_GET['codigo'] ?? '';
        $excludeId = intval($_GET['exclude_id'] ?? 0);
        $stmt = $db->prepare("SELECT id FROM productos WHERE codigo = ? AND id != ?");
        $stmt->bind_param('si', $codigo, $excludeId);
        $stmt->execute();
        echo json_encode(['exists' => $stmt->get_result()->num_rows > 0]);
        break;

    case 'cambiar_password':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $nueva = trim($data['nueva'] ?? '');
        if (strlen($nueva) < 6) { http_response_code(400); die(json_encode(['error' => 'Contraseña muy corta'])); }
        $stmt = $db->prepare("INSERT INTO config (clave, valor) VALUES ('admin_pass', ?) ON DUPLICATE KEY UPDATE valor=?");
        $stmt->bind_param('ss', $nueva, $nueva);
        $stmt->execute();
        echo json_encode(['ok' => true]);
        break;

    case 'login':
        $data = json_decode(file_get_contents('php://input'), true);
        $u = $data['user'] ?? '';
        $p = $data['pass'] ?? '';
        $r = $db->query("SELECT valor FROM config WHERE clave='admin_pass' LIMIT 1");
        $row = $r ? $r->fetch_assoc() : null;
        $validPass = $row ? $row['valor'] : ADMIN_PASS;
        if ($u === ADMIN_USER && $p === $validPass) echo json_encode(['ok' => true]);
        else { http_response_code(401); echo json_encode(['error' => 'Credenciales inválidas']); }
        break;

    case 'producto':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $pvp = isset($data['pvp']) && $data['pvp'] !== '' ? floatval($data['pvp']) : null;
        $orden = intval($data['orden'] ?? 0);
        $multiplo = max(1, intval($data['multiplo'] ?? 1));
        $codigoBarras = isset($data['codigo_barras']) && $data['codigo_barras'] !== '' ? trim($data['codigo_barras']) : null;
        $mostrar = isset($data['mostrar']) ? (intval($data['mostrar']) ? 1 : 0) : 1;
        $stmt = $db->prepare("INSERT INTO productos (codigo,descripcion,categoria,precio_mayorista,pvp,foto,estado,orden,multiplo,codigo_barras,mostrar) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->bind_param('sssddssiisi', $data['codigo'], $data['descripcion'], $data['categoria'], $data['precio_mayorista'], $pvp, $data['foto'], $data['estado'], $orden, $multiplo, $codigoBarras, $mostrar);
        if ($stmt->execute()) {
            $newId = $db->insert_id;
            $qd = $db->prepare("DELETE FROM sync_descartados WHERE codigo=?");
            $qd->bind_param('s', $data['codigo']);
            $qd->execute();
            // Guardar colores
            $colores = $data['colores'] ?? [];
            foreach ($colores as $cid) {
                $cid = intval($cid);
                $cs = $db->prepare("INSERT IGNORE INTO producto_colores (producto_id, color_id) VALUES (?,?)");
                $cs->bind_param('ii', $newId, $cid);
                $cs->execute();
            }
            echo json_encode(['ok' => true, 'id' => $newId]);
        } else { http_response_code(400); echo json_encode(['error' => $db->error]); }
        break;

    case 'editar':
        $id = intval($_GET['id'] ?? 0);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $pvp = isset($data['pvp']) && $data['pvp'] !== '' ? floatval($data['pvp']) : null;
        $multiplo = max(1, intval($data['multiplo'] ?? 1));
        $codigoBarras = isset($data['codigo_barras']) && $data['codigo_barras'] !== '' ? trim($data['codigo_barras']) : null;
        $mostrar = isset($data['mostrar']) ? (intval($data['mostrar']) ? 1 : 0) : 1;
        // Mantener el orden actual si no se pasa uno
        $ordenActual = $db->query("SELECT orden FROM productos WHERE id=$id")->fetch_assoc();
        $orden = isset($data['orden']) && $data['orden'] !== '' ? intval($data['orden']) : ($ordenActual['orden'] ?? 0);
        $stmt = $db->prepare("UPDATE productos SET codigo=?,descripcion=?,categoria=?,precio_mayorista=?,pvp=?,foto=?,estado=?,orden=?,multiplo=?,codigo_barras=?,mostrar=?,updated_at=NOW() WHERE id=?");
        $stmt->bind_param('sssddssiisii', $data['codigo'], $data['descripcion'], $data['categoria'], $data['precio_mayorista'], $pvp, $data['foto'], $data['estado'], $orden, $multiplo, $codigoBarras, $mostrar, $id);
        if ($stmt->execute()) {
            // Solo actualizar colores si el campo viene en el request
            if (isset($data['colores'])) {
                $delStmt = $db->prepare("DELETE FROM producto_colores WHERE producto_id=?");
                $delStmt->bind_param('i', $id);
                $delStmt->execute();
                foreach ($data['colores'] as $cid) {
                    $cid = intval($cid);
                    $cs = $db->prepare("INSERT IGNORE INTO producto_colores (producto_id, color_id) VALUES (?,?)");
                    $cs->bind_param('ii', $id, $cid);
                    $cs->execute();
                }
            }
            echo json_encode(['ok' => true]);
        } else { http_response_code(400); echo json_encode(['error' => $db->error]); }
        break;

    case 'eliminar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $id = intval($_GET['id'] ?? 0);
        $stmtFoto = $db->prepare("SELECT foto, codigo FROM productos WHERE id=?");
        $stmtFoto->bind_param('i', $id);
        $stmtFoto->execute();
        $prod = $stmtFoto->get_result()->fetch_assoc();
        $stmt = $db->prepare("DELETE FROM productos WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        if ($prod && !empty($prod['codigo'])) {
            $dc = $db->prepare("INSERT IGNORE INTO sync_descartados (codigo) VALUES (?)");
            $dc->bind_param('s', $prod['codigo']);
            $dc->execute();
        }
        $deleted_img = false;
        if ($prod) {
            $imgPath = null;
            if (!empty($prod['foto']) && strpos($prod['foto'], 'http') === false) {
                $imgPath = __DIR__ . '/' . $prod['foto'];
            } else {
                $codigo = str_replace('/', '_', $prod['codigo'] ?? '');
                $imgPath = __DIR__ . '/imgs/' . $codigo . '.jpeg';
            }
            if ($imgPath && file_exists($imgPath)) { unlink($imgPath); $deleted_img = true; }
        }
        echo json_encode(['ok' => true, 'affected' => $stmt->affected_rows, 'deleted_img' => $deleted_img]);
        break;

    case 'reordenar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        foreach ($data['orden'] ?? [] as $item) {
            $id = intval($item['id']); $o = intval($item['orden']);
            $stmt = $db->prepare("UPDATE productos SET orden=? WHERE id=?");
            $stmt->bind_param('ii', $o, $id);
            $stmt->execute();
        }
        echo json_encode(['ok' => true]);
        break;

    case 'reordenar_categorias':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        foreach ($data['orden'] ?? [] as $item) {
            $id = intval($item['id']); $o = intval($item['orden']);
            $stmt = $db->prepare("UPDATE categorias SET orden=? WHERE id=?");
            $stmt->bind_param('ii', $o, $id);
            $stmt->execute();
        }
        echo json_encode(['ok' => true]);
        break;

    case 'importar':
        $data = json_decode(file_get_contents('php://input'), true);
        $creds = $data['creds'] ?? [];
        if (($creds['user'] ?? '') !== ADMIN_USER || ($creds['pass'] ?? '') !== ADMIN_PASS) {
            http_response_code(401); die(json_encode(['error' => 'No autorizado']));
        }
        $productos = $data['productos'] ?? [];
        $imported = 0; $errors = [];
        $cats = array_unique(array_column($productos, 'CATEGORIA'));
        foreach ($cats as $i => $cat) {
            $stmt = $db->prepare("INSERT IGNORE INTO categorias (nombre, orden) VALUES (?, ?)");
            $stmt->bind_param('si', $cat, $i);
            $stmt->execute();
        }
        foreach ($productos as $p) {
            $pvp = isset($p['PVP']) && $p['PVP'] !== '' ? floatval($p['PVP']) : null;
            $foto = $p['FOTO'] ?? null; $o = 0; $multiplo = 1;
            $estado = strtoupper($p['ESTADO'] ?? 'DISPONIBLE');
            $codigoBarras = isset($p['CODIGO_BARRAS']) && $p['CODIGO_BARRAS'] !== '' ? trim($p['CODIGO_BARRAS']) : null;
            $stmt = $db->prepare("INSERT IGNORE INTO productos (codigo,descripcion,categoria,precio_mayorista,pvp,foto,estado,orden,multiplo,codigo_barras) VALUES (?,?,?,?,?,?,?,?,?,?)");
            $stmt->bind_param('sssddssiis', $p['CODIGO'], $p['DESCRIPCION'], $p['CATEGORIA'], $p['PRECIO_MAYORISTA'], $pvp, $foto, $estado, $o, $multiplo, $codigoBarras);
            if ($stmt->execute()) $imported++;
            else $errors[] = $p['CODIGO'];
        }
        echo json_encode(['ok' => true, 'imported' => $imported, 'errors' => $errors]);
        break;

    case 'importar_masivo':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $productos = $data['productos'] ?? [];
        if (empty($productos)) { http_response_code(400); die(json_encode(['error' => 'Sin productos'])); }
        $imported = 0; $updated = 0; $errors = [];

        // ID único para este lote — permite identificar y revertir la importación
        $import_id = 'imp_' . date('Ymd_His') . '_' . substr(uniqid(), -4);

        // Limpiar snapshots con más de 30 días
        $db->query("DELETE FROM import_snapshots WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");

        // Asegurar que las categorías nuevas existan
        $cats = array_unique(array_column($productos, 'CATEGORIA'));
        $cats = array_filter($cats);
        foreach (array_values($cats) as $i => $cat) {
            $stmt = $db->prepare("INSERT IGNORE INTO categorias (nombre, orden) VALUES (?, ?)");
            $stmt->bind_param('si', $cat, $i);
            $stmt->execute();
        }

        foreach ($productos as $p) {
            $codigo = trim($p['CODIGO'] ?? '');
            if (!$codigo) { $errors[] = ['codigo' => '(vacío)', 'motivo' => 'CODIGO obligatorio']; continue; }

            // ¿Existe el producto?
            $chk = $db->prepare("SELECT codigo,descripcion,categoria,precio_mayorista,pvp,estado,codigo_barras,mostrar,multiplo FROM productos WHERE codigo=?");
            $chk->bind_param('s', $codigo); $chk->execute();
            $existing = $chk->get_result()->fetch_assoc();

            if ($existing) {
                // Guardar snapshot ANTES de modificar
                $prevJson = json_encode($existing, JSON_UNESCAPED_UNICODE);
                $snapStmt = $db->prepare("INSERT INTO import_snapshots (import_id, codigo, accion, datos_anteriores) VALUES (?,?,'updated',?)");
                $snapStmt->bind_param('sss', $import_id, $codigo, $prevJson);
                $snapStmt->execute();

                // UPDATE — solo sobreescribir campos no vacíos
                $sets = []; $params = []; $types = '';
                if (isset($p['DESCRIPCION'])    && $p['DESCRIPCION']    !== '') { $sets[] = 'descripcion=?';      $params[] = trim($p['DESCRIPCION']);           $types .= 's'; }
                if (isset($p['CATEGORIA'])      && $p['CATEGORIA']      !== '') { $sets[] = 'categoria=?';        $params[] = trim($p['CATEGORIA']);             $types .= 's'; }
                if (isset($p['PRECIO_MAYORISTA']) && $p['PRECIO_MAYORISTA'] !== '') { $sets[] = 'precio_mayorista=?'; $params[] = floatval($p['PRECIO_MAYORISTA']); $types .= 'd'; }
                if (isset($p['PVP'])            && $p['PVP']            !== '') { $sets[] = 'pvp=?';              $params[] = floatval($p['PVP']);               $types .= 'd'; }
                if (isset($p['ESTADO'])         && $p['ESTADO']         !== '') { $sets[] = 'estado=?';           $params[] = strtoupper(trim($p['ESTADO']));    $types .= 's'; }
                if (isset($p['CODIGO_BARRAS'])  && $p['CODIGO_BARRAS']  !== '') { $sets[] = 'codigo_barras=?';    $params[] = trim($p['CODIGO_BARRAS']);          $types .= 's'; }
                if (isset($p['MOSTRAR'])        && $p['MOSTRAR']        !== '') { $sets[] = 'mostrar=?';          $params[] = parse_mostrar_valor($p['MOSTRAR']); $types .= 'i'; }
                if (isset($p['MULTIPLO'])       && $p['MULTIPLO']       !== '') { $sets[] = 'multiplo=?';         $params[] = max(1, intval($p['MULTIPLO']));    $types .= 'i'; }
                if (empty($sets)) { $updated++; continue; }
                $params[] = $codigo; $types .= 's';
                $stmt = $db->prepare("UPDATE productos SET " . implode(',', $sets) . " WHERE codigo=?");
                $stmt->bind_param($types, ...$params);
                if ($stmt->execute()) $updated++;
                else $errors[] = ['codigo' => $codigo, 'motivo' => $db->error];
            } else {
                // INSERT — guardar snapshot de tipo 'inserted' (para poder eliminarlo al revertir)
                $snapStmt = $db->prepare("INSERT INTO import_snapshots (import_id, codigo, accion, datos_anteriores) VALUES (?,?,'inserted',NULL)");
                $snapStmt->bind_param('ss', $import_id, $codigo);
                $snapStmt->execute();

                $desc   = trim($p['DESCRIPCION'] ?? '');
                $cat    = trim($p['CATEGORIA']   ?? '');
                $may    = floatval($p['PRECIO_MAYORISTA'] ?? 0);
                $pvp    = isset($p['PVP']) && $p['PVP'] !== '' ? floatval($p['PVP']) : null;
                $estado = strtoupper(trim($p['ESTADO'] ?? 'DISPONIBLE'));
                $cb     = isset($p['CODIGO_BARRAS']) && $p['CODIGO_BARRAS'] !== '' ? trim($p['CODIGO_BARRAS']) : null;
                $mostrar = isset($p['MOSTRAR']) && $p['MOSTRAR'] !== '' ? parse_mostrar_valor($p['MOSTRAR']) : 1;
                if (!$desc || !$cat) { $errors[] = ['codigo' => $codigo, 'motivo' => 'DESCRIPCION y CATEGORIA obligatorias para producto nuevo']; continue; }
                $o = 0;
                $multiplo = isset($p['MULTIPLO']) && $p['MULTIPLO'] !== '' ? max(1, intval($p['MULTIPLO'])) : 1;
                $stmt = $db->prepare("INSERT INTO productos (codigo,descripcion,categoria,precio_mayorista,pvp,estado,orden,multiplo,codigo_barras,mostrar) VALUES (?,?,?,?,?,?,?,?,?,?)");
                $stmt->bind_param('sssddsiisi', $codigo, $desc, $cat, $may, $pvp, $estado, $o, $multiplo, $cb, $mostrar);
                if ($stmt->execute()) {
                    $imported++;
                    $qd = $db->prepare("DELETE FROM sync_descartados WHERE codigo=?");
                    $qd->bind_param('s', $codigo);
                    $qd->execute();
                }
                else $errors[] = ['codigo' => $codigo, 'motivo' => $db->error];
            }
        }
        echo json_encode(['ok' => true, 'imported' => $imported, 'updated' => $updated, 'errors' => $errors, 'import_id' => $import_id]);
        break;

    case 'import_last':
        // Devuelve metadatos de la importación manual más reciente (para mostrar el botón Deshacer al cargar la página)
        // Excluye corridas de sync con Manager (import_id con prefijo sync_) — esas no se deshacen desde este banner
        $r = $db->query("SELECT import_id, created_at, COUNT(*) as n FROM import_snapshots WHERE import_id NOT LIKE 'sync\\_%' GROUP BY import_id, created_at ORDER BY created_at DESC LIMIT 1");
        $row = $r ? $r->fetch_assoc() : null;
        echo json_encode($row ? ['ok' => true, 'import_id' => $row['import_id'], 'created_at' => $row['created_at'], 'n' => intval($row['n'])] : ['ok' => true, 'import_id' => null]);
        break;


    case 'check_codigos':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $codigos = array_values(array_filter(array_map('trim', $data['codigos'] ?? []), 'strlen'));
        if (!$codigos) { echo json_encode(['ok' => true, 'productos' => (object)[]]); break; }
        $ph = implode(',', array_fill(0, count($codigos), '?'));
        $types = str_repeat('s', count($codigos));
        $stmt = $db->prepare("SELECT codigo, descripcion, categoria, precio_mayorista, pvp, estado, codigo_barras, mostrar, multiplo FROM productos WHERE codigo IN ($ph)");
        $stmt->bind_param($types, ...$codigos);
        $stmt->execute();
        $res = $stmt->get_result();
        $productos = [];
        while ($row = $res->fetch_assoc()) { $productos[$row['codigo']] = $row; }
        echo json_encode(['ok' => true, 'productos' => $productos ?: (object)[]]);
        break;

    case 'import_rollback':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $import_id = trim($data['import_id'] ?? '');
        if (!$import_id) { http_response_code(400); die(json_encode(['error' => 'import_id requerido'])); }

        try {
            $r = $db->prepare("SELECT codigo, accion, datos_anteriores FROM import_snapshots WHERE import_id=?");
            if (!$r) throw new Exception("prepare SELECT falló: " . $db->error);
            $r->bind_param('s', $import_id);
            $r->execute();
            $res = $r->get_result();
            if (!$res) throw new Exception("get_result falló: " . $db->error);
            $rows = $res->fetch_all(MYSQLI_ASSOC);
            $r->close();

            if (empty($rows)) { http_response_code(404); die(json_encode(['error' => 'No se encontró esa importación'])); }

            $restored = 0; $errors = [];
            foreach ($rows as $row) {
                if ($row['accion'] === 'updated') {
                    $prev = json_decode($row['datos_anteriores'], true);
                    if (!$prev) { $errors[] = ['codigo' => $row['codigo'], 'motivo' => 'snapshot JSON inválido']; continue; }
                    $desc  = $prev['descripcion']     ?? '';
                    $cat   = $prev['categoria']       ?? '';
                    $pmay  = floatval($prev['precio_mayorista'] ?? 0);
                    $pvp   = isset($prev['pvp']) && $prev['pvp'] !== null ? floatval($prev['pvp']) : null;
                    $est   = $prev['estado']          ?? 'DISPONIBLE';
                    $cb    = isset($prev['codigo_barras']) && $prev['codigo_barras'] !== null ? strval($prev['codigo_barras']) : null;
                    $mostrar = isset($prev['mostrar']) ? intval($prev['mostrar']) : 1;
                    $multiplo = isset($prev['multiplo']) ? max(1, intval($prev['multiplo'])) : 1;
                    $cod   = $row['codigo'];

                    $stmt = $db->prepare("UPDATE productos SET descripcion=?,categoria=?,precio_mayorista=?,pvp=?,estado=?,codigo_barras=?,mostrar=?,multiplo=? WHERE codigo=?");
                    if (!$stmt) throw new Exception("prepare UPDATE falló para " . $cod . ": " . $db->error);
                    $stmt->bind_param('ssddssiis', $desc, $cat, $pmay, $pvp, $est, $cb, $mostrar, $multiplo, $cod);
                    if ($stmt->execute()) $restored++;
                    else $errors[] = ['codigo' => $cod, 'motivo' => $stmt->error];
                    $stmt->close();
                } elseif ($row['accion'] === 'inserted') {
                    $cod = $row['codigo'];
                    $del = $db->prepare("DELETE FROM productos WHERE codigo=?");
                    if (!$del) throw new Exception("prepare DELETE falló para " . $cod . ": " . $db->error);
                    $del->bind_param('s', $cod);
                    $del->execute();
                    $del->close();
                    $restored++;
                }
            }
            // Eliminar snapshots ya usados
            $delSnap = $db->prepare("DELETE FROM import_snapshots WHERE import_id=?");
            if (!$delSnap) throw new Exception("prepare DELETE snapshots falló: " . $db->error);
            $delSnap->bind_param('s', $import_id);
            $delSnap->execute();
            $delSnap->close();

            echo json_encode(['ok' => true, 'restored' => $restored, 'errors' => $errors]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'import_rollback: ' . $e->getMessage()]);
        }
        break;

    case 'categorias':
        $r = $db->query("SELECT * FROM categorias ORDER BY orden, nombre");
        echo json_encode($r->fetch_all(MYSQLI_ASSOC));
        break;

    case 'categoria_crear':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $nombre = mb_strtoupper(trim($data['nombre'] ?? ''), 'UTF-8');
        $orden = intval($data['orden'] ?? 0);
        if (!$nombre) { http_response_code(400); die(json_encode(['error' => 'Nombre requerido'])); }
        $stmt = $db->prepare("INSERT INTO categorias (nombre, orden) VALUES (?, ?)");
        $stmt->bind_param('si', $nombre, $orden);
        if ($stmt->execute()) echo json_encode(['ok' => true, 'id' => $db->insert_id]);
        else { http_response_code(400); echo json_encode(['error' => 'Ya existe esa categoría']); }
        break;

    case 'categoria_editar':
        $id = intval($_GET['id'] ?? 0);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $nombre = mb_strtoupper(trim($data['nombre'] ?? ''), 'UTF-8');
        $orden = intval($data['orden'] ?? 0);
        $oldStmt = $db->prepare("SELECT nombre FROM categorias WHERE id=?");
        $oldStmt->bind_param('i', $id); $oldStmt->execute();
        $old = $oldStmt->get_result()->fetch_assoc();
        if ($old) {
            $stmt = $db->prepare("UPDATE categorias SET nombre=?, orden=? WHERE id=?");
            $stmt->bind_param('sii', $nombre, $orden, $id); $stmt->execute();
            $stmt2 = $db->prepare("UPDATE productos SET categoria=? WHERE categoria=?");
            $stmt2->bind_param('ss', $nombre, $old['nombre']); $stmt2->execute();
        }
        echo json_encode(['ok' => true]);
        break;

    case 'categoria_eliminar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $id = intval($_GET['id'] ?? 0);
        $check = $db->prepare("SELECT COUNT(*) as n FROM productos p JOIN categorias c ON p.categoria=c.nombre WHERE c.id=?");
        $check->bind_param('i', $id); $check->execute();
        $row = $check->get_result()->fetch_assoc();
        if ($row['n'] > 0) { http_response_code(400); echo json_encode(['error' => 'No se puede eliminar: tiene ' . $row['n'] . ' producto(s)']); break; }
        $stmt = $db->prepare("DELETE FROM categorias WHERE id=?");
        $stmt->bind_param('i', $id); $stmt->execute();
        echo json_encode(['ok' => true]);
        break;

    // ── COLORES ───────────────────────────────────────────────────────────────
    case 'colores':
        $r = $db->query("SELECT * FROM colores ORDER BY nombre");
        echo json_encode($r->fetch_all(MYSQLI_ASSOC));
        break;

    case 'color_crear':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $nombre = trim($data['nombre'] ?? '');
        $hex = trim($data['hex'] ?? '');
        if (!$nombre || !$hex) { http_response_code(400); die(json_encode(['error' => 'Nombre y hex requeridos'])); }
        $stmt = $db->prepare("INSERT INTO colores (nombre, hex) VALUES (?, ?)");
        $stmt->bind_param('ss', $nombre, $hex);
        if ($stmt->execute()) echo json_encode(['ok' => true, 'id' => $db->insert_id]);
        else { http_response_code(400); echo json_encode(['error' => 'Ya existe ese color']); }
        break;

    case 'color_editar':
        $id = intval($_GET['id'] ?? 0);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $nombre = trim($data['nombre'] ?? '');
        $hex = trim($data['hex'] ?? '');
        $stmt = $db->prepare("UPDATE colores SET nombre=?, hex=? WHERE id=?");
        $stmt->bind_param('ssi', $nombre, $hex, $id);
        $stmt->execute();
        echo json_encode(['ok' => true]);
        break;

    case 'color_eliminar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $id = intval($_GET['id'] ?? 0);
        $stmt = $db->prepare("DELETE FROM colores WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        echo json_encode(['ok' => true]);
        break;

    case 'config_get':
        // Solo claves públicas — nunca exponer admin_pass ni nada sensible sin auth
        $clavesPublicas = ['whatsapp'];
        $ph = implode(',', array_fill(0, count($clavesPublicas), '?'));
        $stmt = $db->prepare("SELECT clave, valor FROM config WHERE clave IN ($ph)");
        $stmt->bind_param(str_repeat('s', count($clavesPublicas)), ...$clavesPublicas);
        $stmt->execute();
        $r = $stmt->get_result();
        $cfg = [];
        while ($row = $r->fetch_assoc()) $cfg[$row['clave']] = $row['valor'];
        echo json_encode($cfg);
        break;

    // ── DIAGNÓSTICO: conectividad saliente hacia Manager2Max ───────────────────
    // Endpoint de solo lectura contra Manager (EchoPing, sin login) para
    // confirmar que este hosting deja salir HTTP hacia la IP de Manager antes
    // de construir el sync completo. Queda como utilidad permanente de diagnóstico.
    case 'manager_test_conexion':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);

        $resultado = [
            'curl_disponible' => extension_loaded('curl'),
            'allow_url_fopen' => (bool) ini_get('allow_url_fopen'),
            'max_execution_time' => ini_get('max_execution_time'),
        ];

        $url = 'http://190.123.85.167:2022/Api/MaxWeb/EchoPing';
        $inicio = microtime(true);

        if (extension_loaded('curl')) {
            $resultado['metodo'] = 'curl';
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            $respuesta = curl_exec($ch);
            $resultado['error_curl'] = curl_error($ch) ?: null;
            $resultado['http_code'] = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        } else {
            $resultado['metodo'] = 'file_get_contents';
            $ctx = stream_context_create(['http' => ['timeout' => 15, 'ignore_errors' => true]]);
            $respuesta = @file_get_contents($url, false, $ctx);
            $resultado['http_response_header'] = $http_response_header ?? null;
        }

        $resultado['tiempo_segundos'] = round(microtime(true) - $inicio, 3);
        $resultado['respuesta_cruda'] = $respuesta !== false ? $respuesta : null;
        $resultado['ok'] = !empty($respuesta);
        echo json_encode($resultado);
        break;

    // ── SYNC CON MANAGER2MAX ────────────────────────────────────────────────
    case 'manager_sync_preview':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        try {
            $ctx = sync_contexto($db, 'leer');
            $diff = manager_sync_diff($db, $ctx);
            echo json_encode(['ok' => true, 'fuente' => $ctx['fuente']] + $diff);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        }
        break;

    case 'manager_sync_apply':
        set_time_limit(300);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);

        $lockRow = $db->query("SELECT GET_LOCK('manager_sync_lock', 0) as l")->fetch_assoc();
        if (!$lockRow || $lockRow['l'] != 1) {
            http_response_code(409);
            die(json_encode(['error' => 'Ya hay una sincronización en curso, esperá a que termine']));
        }
        try {
            $modoRow = $db->query("SELECT valor FROM config WHERE clave='manager_sync_mode'")->fetch_assoc();
            $modo = $modoRow ? $modoRow['valor'] : 'manual';
            $ctx = sync_contexto($db, 'renovar');
            $diff = manager_sync_diff($db, $ctx);

            // codigos_incluir: si viene (desde el preview manual con checks por
            // fila), solo se aplican esos códigos — permite destildar filas
            // puntuales antes de confirmar. Si no viene (automático/semiautomático/
            // cron), se aplica todo el diff como siempre.
            if (isset($data['codigos_incluir']) && is_array($data['codigos_incluir'])) {
                $incluir = array_flip($data['codigos_incluir']);
                $diff['actualiza'] = array_values(array_filter($diff['actualiza'], function ($it) use ($incluir) {
                    return isset($incluir[$it['codigo']]);
                }));
                $diff['nuevos'] = array_values(array_filter($diff['nuevos'], function ($it) use ($incluir) {
                    return isset($incluir[$it['codigo']]);
                }));
            }

            $runId = 'sync_' . date('Ymd_His') . '_' . substr(uniqid(), -4);
            $resumen = manager_sync_aplicar($db, $diff, $modo, $runId, $ctx);
            echo json_encode(['ok' => true, 'modo' => $modo, 'fuente' => $ctx['fuente'], 'run_id' => $runId, 'por_marca' => $diff['por_marca']] + $resumen);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        } finally {
            $db->query("SELECT RELEASE_LOCK('manager_sync_lock')");
        }
        break;

    case 'manager_sync_cron':
        set_time_limit(300);
        // Sin sesión — autenticado por token, para poder dispararse desde un Cron Job de Ferozo
        $token_recibido = $_GET['token'] ?? '';
        if (!hash_equals(MANAGER_SYNC_TOKEN, $token_recibido)) {
            http_response_code(401);
            die(json_encode(['error' => 'Token inválido']));
        }

        $modoRow = $db->query("SELECT valor FROM config WHERE clave='manager_sync_mode'")->fetch_assoc();
        $modo = $modoRow ? $modoRow['valor'] : 'manual';
        if ($modo === 'manual') {
            echo json_encode(['ok' => true, 'modo' => 'manual', 'accion' => 'ninguna — modo manual, el cron no aplica cambios']);
            break;
        }

        $lockRow = $db->query("SELECT GET_LOCK('manager_sync_lock', 0) as l")->fetch_assoc();
        if (!$lockRow || $lockRow['l'] != 1) {
            http_response_code(409);
            die(json_encode(['error' => 'Ya hay una sincronización en curso']));
        }
        try {
            $ctx = sync_contexto($db, 'renovar');
            $diff = manager_sync_diff($db, $ctx);
            $runId = 'sync_' . date('Ymd_His') . '_' . substr(uniqid(), -4);
            $resumen = manager_sync_aplicar($db, $diff, $modo, $runId, $ctx);
            // El cron corre seguido: no dejar crecer los logs para siempre
            $db->query("DELETE FROM manager_sync_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
            $db->query("DELETE FROM sync_cambios WHERE created_at < DATE_SUB(NOW(), INTERVAL 60 DAY)");
            // Falla parcial (una marca no se pudo leer) → aviso; todo bien → "recuperado" si había una falla avisada
            $fallas = [];
            foreach ($diff['por_marca'] as $m => $r) if (!$r['ok']) $fallas[] = "$m: " . $r['mensaje'];
            if ($fallas) alerta_falla($db, 'mayorista', 'Sincronización mayorista (' . $ctx['fuente'] . ')', implode(' | ', $fallas));
            else alerta_recuperacion($db, 'mayorista', 'Sincronización mayorista');
            echo json_encode(['ok' => true, 'modo' => $modo, 'fuente' => $ctx['fuente'], 'run_id' => $runId, 'por_marca' => $diff['por_marca']] + $resumen);
        } catch (Exception $e) {
            // Queda en el historial (fila GENERAL) y avisa por WhatsApp
            $rid = 'sync_' . date('Ymd_His') . '_err';
            $msg = mb_substr($e->getMessage(), 0, 250);
            $lg = $db->prepare("INSERT INTO manager_sync_log (run_id, marca, ok, mensaje, actualizados, nuevos) VALUES (?, 'GENERAL', 0, ?, 0, 0)");
            $lg->bind_param('ss', $rid, $msg);
            $lg->execute();
            alerta_falla($db, 'mayorista', 'Sincronización mayorista', $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        } finally {
            $db->query("SELECT RELEASE_LOCK('manager_sync_lock')");
        }
        break;

    case 'manager_sync_pendientes_list':
        $r = $db->query("SELECT * FROM manager_sync_pendientes ORDER BY created_at DESC");
        echo json_encode($r->fetch_all(MYSQLI_ASSOC));
        break;

    case 'manager_sync_pendientes_aprobar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $ids = array_map('intval', $data['ids'] ?? []);
        if (!$ids) { http_response_code(400); die(json_encode(['error' => 'ids requerido'])); }
        $runId = 'sync_' . date('Ymd_His') . '_' . substr(uniqid(), -4);
        $creados = 0; $errors = [];
        $ctxFoto = null;
        try { $ctxFoto = sync_contexto($db); } catch (Exception $e) { /* sin foto si falla la fuente, no bloquea la aprobación */ }
        foreach ($ids as $id) {
            $stmt = $db->prepare("SELECT * FROM manager_sync_pendientes WHERE id=?");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $p = $stmt->get_result()->fetch_assoc();
            if (!$p) continue;

            $catStmt = $db->prepare("INSERT IGNORE INTO categorias (nombre) VALUES (?)");
            $catStmt->bind_param('s', $p['categoria']);
            $catStmt->execute();

            $snap = $db->prepare("INSERT INTO import_snapshots (import_id, codigo, accion, datos_anteriores) VALUES (?,?,'inserted',NULL)");
            $snap->bind_param('ss', $runId, $p['codigo']);
            $snap->execute();

            $foto = $ctxFoto ? sync_fetch_foto($ctxFoto, $p['codigo']) : null;
            $o = 0; $multiplo = 1;
            $ins = $db->prepare("INSERT INTO productos (codigo,descripcion,categoria,precio_mayorista,pvp,estado,orden,multiplo,codigo_barras,foto) VALUES (?,?,?,?,?,?,?,?,?,?)");
            $ins->bind_param('sssddsiiss', $p['codigo'], $p['descripcion'], $p['categoria'], $p['precio_mayorista'], $p['pvp'], $p['estado'], $o, $multiplo, $p['codigo_barras'], $foto);
            if ($ins->execute()) {
                $creados++;
                $del = $db->prepare("DELETE FROM manager_sync_pendientes WHERE id=?");
                $del->bind_param('i', $id);
                $del->execute();
            } else {
                $errors[] = ['codigo' => $p['codigo'], 'motivo' => $db->error];
            }
        }
        echo json_encode(['ok' => true, 'creados' => $creados, 'errors' => $errors]);
        break;

    case 'manager_sync_pendientes_rechazar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $ids = array_map('intval', $data['ids'] ?? []);
        if (!$ids) { http_response_code(400); die(json_encode(['error' => 'ids requerido'])); }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $tipos = str_repeat('i', count($ids));
        // Lo rechazado no vuelve a aparecer en la próxima corrida
        $dc = $db->prepare("INSERT IGNORE INTO sync_descartados (codigo) SELECT codigo FROM manager_sync_pendientes WHERE id IN ($ph)");
        $dc->bind_param($tipos, ...$ids);
        $dc->execute();
        $stmt = $db->prepare("DELETE FROM manager_sync_pendientes WHERE id IN ($ph)");
        $stmt->bind_param($tipos, ...$ids);
        $stmt->execute();
        echo json_encode(['ok' => true, 'eliminados' => $stmt->affected_rows]);
        break;

    // Historial para ver "a simple vista" qué cambió y si algo falló: últimas corridas de ambas syncs
    // (solo las que cambiaron algo o fallaron, más el latido de la última de cada una) y los últimos cambios.
    case 'sync_historial':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $corridas = [];
        $r = $db->query("SELECT run_id, MIN(created_at) AS fecha, MIN(ok) AS ok, SUM(actualizados) AS act, SUM(nuevos) AS nue,
                GROUP_CONCAT(IF(mensaje IS NOT NULL AND mensaje<>'', CONCAT(marca, ': ', mensaje), NULL) SEPARATOR ' | ') AS msg
            FROM manager_sync_log GROUP BY run_id ORDER BY fecha DESC LIMIT 60");
        if ($r) while ($row = $r->fetch_assoc()) $corridas[] = ['origen' => 'mayorista'] + $row;
        $r = $db->query("SELECT run_id, created_at AS fecha, ok, actualizados AS act, nuevos AS nue, mensaje AS msg FROM woo_sync_log ORDER BY created_at DESC LIMIT 60");
        if ($r) while ($row = $r->fetch_assoc()) $corridas[] = ['origen' => 'minorista'] + $row;
        usort($corridas, function ($a, $b) { return strcmp($b['fecha'], $a['fecha']); });
        $ultima = ['mayorista' => null, 'minorista' => null];
        $relevantes = [];
        foreach ($corridas as $c) {
            if ($ultima[$c['origen']] === null) $ultima[$c['origen']] = $c;
            if ($c['ok'] == 0 || $c['act'] > 0 || $c['nue'] > 0) $relevantes[] = $c;
        }
        $cambios = [];
        $r = $db->query("SELECT run_id, origen, codigo, descripcion, accion, detalle, created_at FROM sync_cambios ORDER BY id DESC LIMIT 60");
        if ($r) while ($row = $r->fetch_assoc()) $cambios[] = $row;
        echo json_encode(['ok' => true, 'ultima' => $ultima, 'corridas' => array_slice($relevantes, 0, 15), 'cambios' => $cambios,
            'whatsapp_configurado' => wa_configurado(), 'whatsapp_credenciales' => wa_credenciales(), 'wa_destino' => wa_destino()]);
        break;

    // Número al que llegan los avisos por WhatsApp (se edita desde el admin). Vacío = vuelve al de db.php.
    case 'wa_config_set':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $n = preg_replace('/\D/', '', (string)($data['valor'] ?? ''));
        if ($n !== '' && (strlen($n) < 8 || strlen($n) > 15)) {
            http_response_code(400);
            die(json_encode(['error' => 'Número inválido: solo dígitos, con código de país y de área (ej. 5491122334455)']));
        }
        if ($n === '') {
            $db->query("DELETE FROM config WHERE clave='wa_destino'");
        } else {
            $st = $db->prepare("INSERT INTO config (clave, valor) VALUES ('wa_destino', ?) ON DUPLICATE KEY UPDATE valor=?");
            $st->bind_param('ss', $n, $n);
            $st->execute();
        }
        echo json_encode(['ok' => true, 'wa_destino' => wa_destino()]);
        break;

    case 'wa_probar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        if (!wa_credenciales()) { http_response_code(400); die(json_encode(['error' => 'Faltan ULTRAMSG_INSTANCE y ULTRAMSG_TOKEN en el db.php del servidor'])); }
        if (wa_destino() === '') { http_response_code(400); die(json_encode(['error' => 'Cargá primero el número al que avisar'])); }
        if (wa_notificar('✅ Prueba de avisos del catálogo Travel Blue: si leés esto, los avisos de falla de las sincronizaciones llegan a este número.')) {
            echo json_encode(['ok' => true]);
        } else {
            http_response_code(502);
            echo json_encode(['error' => 'Ultramsg no aceptó el mensaje (revisá instancia, token y que el WhatsApp de la instancia esté conectado)']);
        }
        break;

    case 'manager_sync_log_ultimo':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $modoRow = $db->query("SELECT valor FROM config WHERE clave='manager_sync_mode'")->fetch_assoc();
        $modo = $modoRow ? $modoRow['valor'] : 'manual';
        // Fuente de datos: la elegida (o la que corresponde si nadie eligió) y la que usó la última corrida
        $fRow = $db->query("SELECT valor FROM config WHERE clave='sync_fuente'")->fetch_assoc();
        $fUlt = $db->query("SELECT valor FROM config WHERE clave='manager_sync_fuente_ultima'")->fetch_assoc();
        $fuenteInfo = [
            'fuente' => $fRow ? $fRow['valor'] : (odoo_configurado() ? 'odoo' : 'manager'),
            'fuente_elegida' => $fRow ? true : false,
            'odoo_configurado' => odoo_configurado(),
            'fuente_ultima_corrida' => $fUlt ? $fUlt['valor'] : null,
        ];
        // Estado de la clave de Odoo (nunca el valor de la clave, solo vencimiento y estado)
        $ck = [];
        $rk = $db->query("SELECT clave, valor FROM config WHERE clave IN ('odoo_clave_expira','odoo_clave_estado','odoo_clave_renovada')");
        if ($rk) while ($row = $rk->fetch_assoc()) $ck[$row['clave']] = $row['valor'];
        $fuenteInfo['odoo_clave_expira'] = ($ck['odoo_clave_expira'] ?? '') !== '' ? $ck['odoo_clave_expira'] : null;
        $fuenteInfo['odoo_clave_estado'] = $ck['odoo_clave_estado'] ?? null;
        $fuenteInfo['odoo_clave_renovada'] = $ck['odoo_clave_renovada'] ?? null;
        $fuenteInfo['whatsapp_configurado'] = wa_configurado();
        // Con el cron corriendo seguido, la última corrida casi siempre es "sin cambios" y no tiene
        // nada para deshacer: el botón Deshacer apunta a la última corrida que SÍ cambió algo.
        $conCambios = $db->query("SELECT import_id, MIN(created_at) AS creado FROM import_snapshots WHERE import_id LIKE 'sync\_%' GROUP BY import_id ORDER BY creado DESC LIMIT 1")->fetch_assoc();
        $fuenteInfo['run_con_cambios'] = $conCambios ? $conCambios['import_id'] : null;
        $fuenteInfo['run_con_cambios_fecha'] = $conCambios ? $conCambios['creado'] : null;
        $ultimo = $db->query("SELECT run_id FROM manager_sync_log ORDER BY created_at DESC LIMIT 1")->fetch_assoc();
        if (!$ultimo) { echo json_encode(['ok' => true, 'modo' => $modo, 'run_id' => null, 'filas' => []] + $fuenteInfo); break; }
        $stmt = $db->prepare("SELECT marca, ok, mensaje, actualizados, nuevos, created_at FROM manager_sync_log WHERE run_id=?");
        $stmt->bind_param('s', $ultimo['run_id']);
        $stmt->execute();
        echo json_encode(['ok' => true, 'modo' => $modo, 'run_id' => $ultimo['run_id'], 'filas' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)] + $fuenteInfo);
        break;

    // ── SYNC MINORISTA CON WOOCOMMERCE (travelblue.com.ar) ──────────────────
    // Preview con progreso real, en 3 pasos (pedido de Mauricio 08/09/2026 --
    // sin esto, el boton queda en un texto fijo ~2-3 min y da sensacion de
    // colgado). Arma el indice de WooCommerce del lado del cliente en vez
    // del servidor: paso 1 trae los productos base + candidatos a tener
    // variaciones (rapido, 1-2 llamadas); paso 2 el frontend pide las
    // variaciones de a tandas, mostrando progreso real; paso 3 manda el
    // indice ya armado para que el servidor haga el diff contra Manager
    // (rapido, no vuelve a pegarle a WooCommerce). El resultado final es
    // identico al de woo_sync_diff (usa la misma logica, woo_diff_item).

    case 'woo_indexar_paso1':
        set_time_limit(60);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        try {
            $indiceBase = []; $candidatos = [];
            $page = 1;
            while (true) {
                $lote = woo_call('GET', '/products', null, ['page' => $page, 'per_page' => 100, 'status' => 'any']);
                if (!$lote) break;
                foreach ($lote as $p) {
                    if (!empty($p['sku'])) $indiceBase[$p['sku']] = woo_producto_resumen($p);
                    // Ver woo_indexar_productos: no alcanza con type==='variable',
                    // los productos "pending" pueden tener variaciones aunque
                    // digan type=simple.
                    if (($p['type'] ?? '') === 'variable' || ($p['status'] ?? '') !== 'publish') {
                        $candidatos[] = $p['id'];
                    }
                }
                if (count($lote) < 100) break;
                $page++;
            }
            echo json_encode(['ok' => true, 'indice_base' => $indiceBase, 'candidatos' => $candidatos]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        }
        break;

    case 'woo_indexar_variaciones_lote':
        set_time_limit(60);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $ids = $data['product_ids'] ?? [];
        try {
            $indice = [];
            foreach ($ids as $id) {
                $vpage = 1;
                while (true) {
                    $variaciones = woo_call('GET', "/products/" . intval($id) . "/variations", null, ['page' => $vpage, 'per_page' => 100, 'status' => 'any']);
                    if (!$variaciones) break;
                    foreach ($variaciones as $v) {
                        if (!empty($v['sku'])) $indice[$v['sku']] = woo_producto_resumen($v);
                    }
                    if (count($variaciones) < 100) break;
                    $vpage++;
                }
            }
            echo json_encode(['ok' => true, 'indice' => $indice]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        }
        break;

    case 'woo_sync_diff_indexado':
        set_time_limit(60);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $indiceWoo = $data['indice'] ?? [];
        try {
            $ctx = sync_contexto($db, 'leer');
            $items = woo_fetch_travelblue($ctx);
            $categoriasWoo = woo_list_categories();
            $diff = woo_calcular_diff($items, $indiceWoo, $categoriasWoo);
            echo json_encode(['ok' => true] + $diff);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        }
        break;

    // set_time_limit alto en preview/apply/cron: son corridas de ~100
    // llamadas a WooCommerce (uno o dos minutos) -- sin esto, un hosting con
    // max_execution_time bajo (ej. 30s default) podria cortar la corrida a
    // mitad de camino sin ningun aviso claro. Usado por apply/cron (no
    // necesitan progreso, corren de una sola vez del lado del servidor) y
    // como fallback de una sola llamada si hiciera falta.
    case 'woo_sync_preview':
        set_time_limit(300);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        try {
            $ctx = sync_contexto($db, 'leer');
            $diff = woo_sync_diff($ctx);
            echo json_encode(['ok' => true] + $diff);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        }
        break;

    case 'woo_sync_apply':
        set_time_limit(300);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);

        $lockRow = $db->query("SELECT GET_LOCK('woo_sync_lock', 0) as l")->fetch_assoc();
        if (!$lockRow || $lockRow['l'] != 1) {
            http_response_code(409);
            die(json_encode(['error' => 'Ya hay una sincronización minorista en curso, esperá a que termine']));
        }
        try {
            $modoRow = $db->query("SELECT valor FROM config WHERE clave='woo_sync_mode'")->fetch_assoc();
            $modo = $modoRow ? $modoRow['valor'] : 'manual';
            $ctx = sync_contexto($db, 'renovar');
            $diff = woo_sync_diff($ctx);

            // codigos_incluir: igual que manager_sync_apply, permite destildar
            // filas puntuales del preview antes de confirmar.
            if (isset($data['codigos_incluir']) && is_array($data['codigos_incluir'])) {
                $incluir = array_flip($data['codigos_incluir']);
                $diff['actualiza'] = array_values(array_filter($diff['actualiza'], function ($it) use ($incluir) {
                    return isset($incluir[$it['codigo']]);
                }));
                $diff['nuevos'] = array_values(array_filter($diff['nuevos'], function ($it) use ($incluir) {
                    return isset($incluir[$it['codigo']]);
                }));
            }

            $runId = 'woosync_' . date('Ymd_His') . '_' . substr(uniqid(), -4);
            $resumen = woo_sync_aplicar($db, $diff, $modo, $runId, $ctx);
            echo json_encode(['ok' => true, 'modo' => $modo, 'run_id' => $runId] + $resumen);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        } finally {
            $db->query("SELECT RELEASE_LOCK('woo_sync_lock')");
        }
        break;

    // Aplica un diff YA CALCULADO por el preview (woo_indexar_paso1 +
    // woo_indexar_variaciones_lote + woo_sync_diff_indexado), filtrado del
    // lado del cliente a las filas tildadas -- a diferencia de woo_sync_apply
    // (que vuelve a indexar TODO WooCommerce antes de aplicar, pensado para
    // el modo automático/cron que no tiene un preview previo), esto no le
    // pega de nuevo a WooCommerce para armar el diff. Bug real encontrado
    // 08/09/2026: confirmar desde el preview manual recalculaba el indice
    // completo (~2-3 min) antes de aplicar 8 cambios, arriesgando cortarse
    // por algun limite de tiempo del hosting.
    case 'woo_sync_apply_directo':
        set_time_limit(120);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);

        $lockRow = $db->query("SELECT GET_LOCK('woo_sync_lock', 0) as l")->fetch_assoc();
        if (!$lockRow || $lockRow['l'] != 1) {
            http_response_code(409);
            die(json_encode(['error' => 'Ya hay una sincronización minorista en curso, esperá a que termine']));
        }
        try {
            $modoRow = $db->query("SELECT valor FROM config WHERE clave='woo_sync_mode'")->fetch_assoc();
            $modo = $modoRow ? $modoRow['valor'] : 'manual';
            $ctx = sync_contexto($db, 'renovar'); // fuente (Odoo/Manager) y fotos de altas nuevas
            $diff = [
                'actualiza' => is_array($data['actualiza'] ?? null) ? $data['actualiza'] : [],
                'nuevos' => is_array($data['nuevos'] ?? null) ? $data['nuevos'] : [],
            ];
            $runId = 'woosync_' . date('Ymd_His') . '_' . substr(uniqid(), -4);
            $resumen = woo_sync_aplicar($db, $diff, $modo, $runId, $ctx);
            echo json_encode(['ok' => true, 'modo' => $modo, 'run_id' => $runId] + $resumen);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        } finally {
            $db->query("SELECT RELEASE_LOCK('woo_sync_lock')");
        }
        break;

    case 'woo_sync_cron':
        set_time_limit(300);
        // Sin sesión — autenticado por token, para poder dispararse desde un Cron Job de Ferozo
        // Acepta el token propio del minorista o el del sync mayorista (los dos solo disparan syncs)
        $token_recibido = (string)($_GET['token'] ?? '');
        if (!hash_equals(WOO_SYNC_TOKEN, $token_recibido) && !hash_equals(MANAGER_SYNC_TOKEN, $token_recibido)) {
            http_response_code(401);
            die(json_encode(['error' => 'Token inválido']));
        }

        $modoRow = $db->query("SELECT valor FROM config WHERE clave='woo_sync_mode'")->fetch_assoc();
        $modo = $modoRow ? $modoRow['valor'] : 'manual';
        if ($modo === 'manual') {
            echo json_encode(['ok' => true, 'modo' => 'manual', 'accion' => 'ninguna — modo manual, el cron no aplica cambios']);
            break;
        }

        $lockRow = $db->query("SELECT GET_LOCK('woo_sync_lock', 0) as l")->fetch_assoc();
        if (!$lockRow || $lockRow['l'] != 1) {
            http_response_code(409);
            die(json_encode(['error' => 'Ya hay una sincronización minorista en curso']));
        }
        // Tope de 9 min por corrida y registro obligatorio: el 01/12/2026 se vio que corridas
        // que morían a mitad de camino no dejaban ni fila ni aviso (solo se enteraba uno por el
        // candado ocupado). Si la corrida termina de cualquier forma sin cerrar, queda una falla.
        $GLOBALS['woo_deadline'] = time() + 540;
        $GLOBALS['woo_run_cerrado'] = false;
        $GLOBALS['woo_estado'] = ['inicio' => date('Y-m-d H:i:s'), 'fase' => 'iniciando', 'llamadas' => 0];
        woo_progreso_guardar($GLOBALS['woo_estado']);
        register_shutdown_function(function () use ($db) {
            if (!empty($GLOBALS['woo_run_cerrado'])) return;
            try {
                $e = error_get_last();
                $est = $GLOBALS['woo_estado'] ?? [];
                $faseAntes = $est['fase'] ?? '?';
                $est['fase'] = 'interrumpida'; $est['fin'] = date('Y-m-d H:i:s');
                woo_progreso_guardar($est);
                $fatal = $e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
                $msg = 'La corrida del cron minorista se interrumpió sin terminar (' . ($est['llamadas'] ?? 0) . ' pedidos a la tienda, fase ' . $faseAntes . ($fatal ? ', ' . mb_substr($e['message'], 0, 160) : '') . ')';
                $rid = 'woosync_' . date('Ymd_His') . '_err';
                $lg = $db->prepare("INSERT INTO woo_sync_log (run_id, ok, mensaje, actualizados, nuevos) VALUES (?, 0, ?, 0, 0)");
                $lg->bind_param('ss', $rid, $msg);
                $lg->execute();
                alerta_falla($db, 'minorista', 'Sincronización minorista', $msg);
            } catch (Throwable $t) { }
        });
        try {
            $GLOBALS['woo_estado']['fase'] = 'leyendo Odoo y la tienda';
            $ctx = sync_contexto($db, 'renovar');
            $diff = woo_sync_diff($ctx, true);
            $GLOBALS['woo_estado']['fase'] = 'aplicando cambios (' . count($diff['actualiza']) . ' a actualizar, ' . count($diff['nuevos']) . ' nuevos)';
            woo_progreso_guardar($GLOBALS['woo_estado']);
            $runId = 'woosync_' . date('Ymd_His') . '_' . substr(uniqid(), -4);
            $resumen = woo_sync_aplicar($db, $diff, $modo, $runId, $ctx);
            $GLOBALS['woo_run_cerrado'] = true;
            $GLOBALS['woo_estado']['fase'] = 'terminada ok'; $GLOBALS['woo_estado']['fin'] = date('Y-m-d H:i:s');
            woo_progreso_guardar($GLOBALS['woo_estado']);
            $db->query("DELETE FROM woo_sync_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
            alerta_altas_minorista($resumen['altas'] ?? []);
            if (!empty($resumen['errores'])) {
                $primeros = array_map(function ($e) { return $e['codigo'] . ': ' . mb_substr($e['motivo'], 0, 80); }, array_slice($resumen['errores'], 0, 3));
                alerta_falla($db, 'minorista', 'Sincronización minorista (' . $ctx['fuente'] . ')', count($resumen['errores']) . ' error(es) al aplicar — ' . implode(' | ', $primeros));
            } else {
                alerta_recuperacion($db, 'minorista', 'Sincronización minorista');
            }
            echo json_encode(['ok' => true, 'modo' => $modo, 'fuente' => $ctx['fuente'], 'run_id' => $runId] + $resumen);
        } catch (Exception $e) {
            $GLOBALS['woo_run_cerrado'] = true;
            $GLOBALS['woo_estado']['fase'] = 'falló: ' . mb_substr($e->getMessage(), 0, 120); $GLOBALS['woo_estado']['fin'] = date('Y-m-d H:i:s');
            woo_progreso_guardar($GLOBALS['woo_estado']);
            $rid = 'woosync_' . date('Ymd_His') . '_err';
            $msg = $e->getMessage();
            $lg = $db->prepare("INSERT INTO woo_sync_log (run_id, ok, mensaje, actualizados, nuevos) VALUES (?, 0, ?, 0, 0)");
            $lg->bind_param('ss', $rid, $msg);
            $lg->execute();
            alerta_falla($db, 'minorista', 'Sincronización minorista', $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);
        } finally {
            $db->query("SELECT RELEASE_LOCK('woo_sync_lock')");
        }
        break;

    // Estado de la última corrida del cron minorista (para diagnosticar sin entrar al servidor):
    // mismo token que el cron. Solo lectura.
    case 'woo_sync_estado':
        $t = (string)($_GET['token'] ?? '');
        if (!hash_equals(WOO_SYNC_TOKEN, $t) && !hash_equals(MANAGER_SYNC_TOKEN, $t)) {
            http_response_code(401);
            die(json_encode(['error' => 'Token inválido']));
        }
        $row = $db->query("SELECT data AS valor FROM woo_indice_cache WHERE clave='estado'")->fetch_assoc();
        $lk = $db->query("SELECT IS_FREE_LOCK('woo_sync_lock') AS libre")->fetch_assoc();
        echo json_encode(['ok' => true, 'ahora' => date('Y-m-d H:i:s'), 'candado_libre' => !empty($lk['libre']), 'estado' => $row ? json_decode($row['valor'], true) : null], JSON_UNESCAPED_UNICODE);
        break;

    case 'woo_sync_log_ultimo':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $modoRow = $db->query("SELECT valor FROM config WHERE clave='woo_sync_mode'")->fetch_assoc();
        $modo = $modoRow ? $modoRow['valor'] : 'manual';
        $ultimo = $db->query("SELECT * FROM woo_sync_log ORDER BY created_at DESC LIMIT 1")->fetch_assoc();
        // Progreso de la última corrida del cron (modo del índice, pedidos a la tienda, tiempos).
        $estRow = $db->query("SELECT data AS valor FROM woo_indice_cache WHERE clave='estado'")->fetch_assoc();
        echo json_encode(['ok' => true, 'modo' => $modo, 'ultimo' => $ultimo ?: null, 'estado' => $estRow ? json_decode($estRow['valor'], true) : null]);
        break;

    case 'config_set':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $clave = $data['clave'] ?? ''; $valor = $data['valor'] ?? '';
        if (!$clave) { http_response_code(400); die(json_encode(['error' => 'Clave requerida'])); }
        $stmt = $db->prepare("INSERT INTO config (clave, valor) VALUES (?,?) ON DUPLICATE KEY UPDATE valor=?");
        $stmt->bind_param('sss', $clave, $valor, $valor); $stmt->execute();
        echo json_encode(['ok' => true]);
        break;

    // ── TRANSPORTES ───────────────────────────────────────────────────────────
    case 'transportes':
        $r = $db->query("SELECT * FROM transportes WHERE activo=1 ORDER BY orden, nombre");
        echo json_encode($r->fetch_all(MYSQLI_ASSOC));
        break;

    case 'transporte_crear':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $nombre = mb_strtoupper(trim($data['nombre'] ?? ''), 'UTF-8');
        $orden = intval($data['orden'] ?? 0);
        if (!$nombre) { http_response_code(400); die(json_encode(['error' => 'Nombre requerido'])); }
        $stmt = $db->prepare("INSERT INTO transportes (nombre, orden) VALUES (?, ?)");
        $stmt->bind_param('si', $nombre, $orden);
        if ($stmt->execute()) echo json_encode(['ok' => true, 'id' => $db->insert_id]);
        else { http_response_code(400); echo json_encode(['error' => 'Ya existe']); }
        break;

    case 'transporte_editar':
        $id = intval($_GET['id'] ?? 0);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $nombre = mb_strtoupper(trim($data['nombre'] ?? ''), 'UTF-8');
        $stmt = $db->prepare("UPDATE transportes SET nombre=? WHERE id=?");
        $stmt->bind_param('si', $nombre, $id);
        $stmt->execute();
        echo json_encode(['ok' => true]);
        break;

    case 'transporte_eliminar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $id = intval($_GET['id'] ?? 0);
        $stmt = $db->prepare("UPDATE transportes SET activo=0 WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        echo json_encode(['ok' => true]);
        break;

    // ── CLIENTES ──────────────────────────────────────────────────────────────
    case 'cliente_buscar':
        $tel = trim($_GET['telefono'] ?? '');
        $tel = normalizarTel($tel);
        $stmt = $db->prepare("SELECT * FROM clientes WHERE telefono=?");
        $stmt->bind_param('s', $tel);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if ($row) echo json_encode(['found' => true, 'cliente' => $row]);
        else echo json_encode(['found' => false]);
        break;

    case 'cliente_guardar':
        $data = json_decode(file_get_contents('php://input'), true);
        $tel = normalizarTel($data['telefono'] ?? '');
        if (!$tel) { http_response_code(400); die(json_encode(['error' => 'Teléfono requerido'])); }
        $nombre    = trim($data['nombre'] ?? '');
        if (!$nombre) { http_response_code(400); die(json_encode(['error' => 'Nombre requerido'])); }
        $cuit_dni  = $data['cuit_dni']  ?? null;
        $email     = $data['email']     ?? null;
        $domicilio = $data['domicilio'] ?? null;
        $localidad = $data['localidad'] ?? null;
        $cp        = $data['cp']        ?? null;
        $provincia = $data['provincia'] ?? null;
        $transporte= $data['transporte']?? null;
        $notas     = $data['notas']     ?? null;
        $stmt = $db->prepare("INSERT INTO clientes (telefono,nombre,cuit_dni,email,domicilio,localidad,cp,provincia,transporte,notas)
            VALUES (?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE nombre=VALUES(nombre),cuit_dni=VALUES(cuit_dni),email=VALUES(email),
            domicilio=VALUES(domicilio),localidad=VALUES(localidad),cp=VALUES(cp),
            provincia=VALUES(provincia),transporte=VALUES(transporte),notas=VALUES(notas)");
        $stmt->bind_param('ssssssssss', $tel, $nombre, $cuit_dni, $email, $domicilio, $localidad, $cp, $provincia, $transporte, $notas);
        if ($stmt->execute()) {
            $idCliente = $db->insert_id ?: $db->query("SELECT id FROM clientes WHERE telefono='" . $db->real_escape_string($tel) . "'")->fetch_assoc()['id'];
            echo json_encode(['ok' => true, 'id' => $idCliente, 'telefono' => $tel]);
        } else { http_response_code(400); echo json_encode(['error' => $db->error]); }
        break;

    case 'clientes':
        $q = $_GET['q'] ?? '';
        $vista = $_GET['vista'] ?? 'activos';
        $sql = "SELECT c.*, COUNT(CASE WHEN p.estado != 'ELIMINADO' THEN 1 END) as total_pedidos
                FROM clientes c LEFT JOIN pedidos p ON p.cliente_id=c.id WHERE 1=1";
        if ($vista === 'activos') $sql .= " AND c.eliminado=0";
        elseif ($vista === 'eliminados') $sql .= " AND c.eliminado=1";
        if ($q) $sql .= " AND (c.nombre LIKE '%" . $db->real_escape_string($q) . "%' OR c.telefono LIKE '%" . $db->real_escape_string($q) . "%' OR c.cuit_dni LIKE '%" . $db->real_escape_string($q) . "%')";
        $sql .= " GROUP BY c.id ORDER BY c.nombre";
        echo json_encode($db->query($sql)->fetch_all(MYSQLI_ASSOC));
        break;

    case 'cliente_crear':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $tel = normalizarTel($data['telefono'] ?? '');
        $nombre = trim($data['nombre'] ?? '');
        if (!$tel || !$nombre) { http_response_code(400); die(json_encode(['error' => 'Teléfono y nombre son requeridos'])); }
        $cuit_dni = $data['cuit_dni'] ?? null; $email = $data['email'] ?? null;
        $domicilio = $data['domicilio'] ?? null; $localidad = $data['localidad'] ?? null;
        $cp = $data['cp'] ?? null; $provincia = $data['provincia'] ?? null;
        $transporte = $data['transporte'] ?? null; $notas = $data['notas'] ?? null;
        $stmt = $db->prepare("INSERT INTO clientes (telefono,nombre,cuit_dni,email,domicilio,localidad,cp,provincia,transporte,notas) VALUES (?,?,?,?,?,?,?,?,?,?)");
        $stmt->bind_param('ssssssssss', $tel, $nombre, $cuit_dni, $email, $domicilio, $localidad, $cp, $provincia, $transporte, $notas);
        if ($stmt->execute()) echo json_encode(['ok' => true, 'id' => $db->insert_id]);
        else { http_response_code(400); echo json_encode(['error' => 'El teléfono ya existe']); }
        break;

    case 'cliente_eliminar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $id = intval($_GET['id'] ?? 0);
        $db->query("UPDATE clientes SET eliminado=1 WHERE id=$id");
        echo json_encode(['ok' => true]);
        break;

    case 'cliente_restaurar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $id = intval($_GET['id'] ?? 0);
        $db->query("UPDATE clientes SET eliminado=0 WHERE id=$id");
        echo json_encode(['ok' => true]);
        break;

    case 'cliente_editar':
        $id = intval($_GET['id'] ?? 0);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $stmt = $db->prepare("UPDATE clientes SET nombre=?,cuit_dni=?,email=?,domicilio=?,localidad=?,cp=?,provincia=?,transporte=?,notas=? WHERE id=?");
        $stmt->bind_param('sssssssssi',
            $data['nombre'], $data['cuit_dni'], $data['email'],
            $data['domicilio'], $data['localidad'], $data['cp'],
            $data['provincia'], $data['transporte'], $data['notas'], $id
        );
        $stmt->execute();
        echo json_encode(['ok' => true]);
        break;

    // ── PEDIDOS ───────────────────────────────────────────────────────────────
    case 'pedido_crear':
        $data = json_decode(file_get_contents('php://input'), true);
        $cliente_id = intval($data['cliente_id'] ?? 0);
        $total = floatval($data['total'] ?? 0);
        $items = $data['items'] ?? [];
        $obs = $data['observaciones'] ?? '';
        if (!$cliente_id || !$items) { http_response_code(400); die(json_encode(['error' => 'Datos incompletos'])); }
        $stmt = $db->prepare("INSERT INTO pedidos (cliente_id,estado,total,observaciones) VALUES (?,?,?,?)");
        $estado = 'PENDIENTE';
        $stmt->bind_param('isds', $cliente_id, $estado, $total, $obs);
        if ($stmt->execute()) {
            $pedido_id = $db->insert_id;
            foreach ($items as $item) {
                $is = $db->prepare("INSERT INTO pedido_items (pedido_id,codigo,descripcion,cantidad,precio_unitario,subtotal) VALUES (?,?,?,?,?,?)");
                $is->bind_param('issidd', $pedido_id, $item['codigo'], $item['descripcion'], $item['cantidad'], $item['precio_unitario'], $item['subtotal']);
                $is->execute();
            }
            // Registrar estado inicial
            $es = $db->prepare("INSERT INTO pedido_estados (pedido_id,estado) VALUES (?,?)");
            $es->bind_param('is', $pedido_id, $estado);
            $es->execute();
            echo json_encode(['ok' => true, 'id' => $pedido_id]);
        } else { http_response_code(400); echo json_encode(['error' => $db->error]); }
        break;

    case 'pedidos':
        $q = $_GET['q'] ?? '';
        $est = $_GET['estado'] ?? '';
        $vista = $_GET['vista'] ?? 'activos'; // activos | todos | eliminados
        $sql = "SELECT p.*, c.nombre as cliente_nombre, c.telefono as cliente_tel
                FROM pedidos p JOIN clientes c ON p.cliente_id=c.id WHERE 1=1";
        if ($vista === 'activos') $sql .= " AND p.estado != 'ELIMINADO'";
        elseif ($vista === 'eliminados') $sql .= " AND p.estado = 'ELIMINADO'";
        // 'todos' no filtra por estado de eliminado
        if ($q) $sql .= " AND (c.nombre LIKE '%" . $db->real_escape_string($q) . "%' OR c.telefono LIKE '%" . $db->real_escape_string($q) . "%')";
        if ($est && $est !== 'ELIMINADO') $sql .= " AND p.estado='" . $db->real_escape_string($est) . "'";
        elseif ($est === 'ELIMINADO') $sql .= " AND p.estado='ELIMINADO'";
        if (!empty($_GET['cliente_id'])) $sql .= " AND p.cliente_id=" . intval($_GET['cliente_id']);
        $sql .= " ORDER BY p.created_at DESC";
        echo json_encode($db->query($sql)->fetch_all(MYSQLI_ASSOC));
        break;

    case 'pedido_eliminar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $id = intval($_GET['id'] ?? 0);
        $estado = 'ELIMINADO';
        $stmt = $db->prepare("UPDATE pedidos SET estado=? WHERE id=?");
        $stmt->bind_param('si', $estado, $id);
        $stmt->execute();
        // Registrar en historial
        $es = $db->prepare("INSERT INTO pedido_estados (pedido_id,estado) VALUES (?,?)");
        $es->bind_param('is', $id, $estado);
        $es->execute();
        echo json_encode(['ok' => true]);
        break;

    case 'pedido_restaurar':
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $id = intval($_GET['id'] ?? 0);
        $estado = 'PENDIENTE';
        $stmt = $db->prepare("UPDATE pedidos SET estado=? WHERE id=?");
        $stmt->bind_param('si', $estado, $id);
        $stmt->execute();
        $es = $db->prepare("INSERT INTO pedido_estados (pedido_id,estado) VALUES (?,?)");
        $es->bind_param('is', $id, $estado);
        $es->execute();
        echo json_encode(['ok' => true]);
        break;

    case 'pedido_detalle':
        $id = intval($_GET['id'] ?? 0);
        $pedido = $db->query("SELECT p.*, c.nombre as cliente_nombre, c.telefono as cliente_tel,
            c.cuit_dni, c.email, c.domicilio, c.localidad, c.cp, c.provincia, c.transporte
            FROM pedidos p JOIN clientes c ON p.cliente_id=c.id WHERE p.id=$id")->fetch_assoc();
        if (!$pedido) { http_response_code(404); die(json_encode(['error' => 'No encontrado'])); }
        $pedido['items'] = $db->query("SELECT * FROM pedido_items WHERE pedido_id=$id")->fetch_all(MYSQLI_ASSOC);
        $pedido['historial'] = $db->query("SELECT * FROM pedido_estados WHERE pedido_id=$id ORDER BY created_at ASC")->fetch_all(MYSQLI_ASSOC);
        echo json_encode($pedido);
        break;

    case 'pedido_estado':
        $id = intval($_GET['id'] ?? 0);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $estado = $data['estado'] ?? '';
        $stmt = $db->prepare("UPDATE pedidos SET estado=? WHERE id=?");
        $stmt->bind_param('si', $estado, $id);
        $stmt->execute();
        $es = $db->prepare("INSERT INTO pedido_estados (pedido_id,estado) VALUES (?,?)");
        $es->bind_param('is', $id, $estado);
        $es->execute();
        echo json_encode(['ok' => true]);
        break;

    case 'pedido_actualizar':
        $id = intval($_GET['id'] ?? 0);
        $data = json_decode(file_get_contents('php://input'), true);
        checkAuth($data);
        $obs = $data['observaciones'] ?? '';
        $facturas = $data['facturas'] ?? '';
        $stmt = $db->prepare("UPDATE pedidos SET observaciones=?,facturas=? WHERE id=?");
        $stmt->bind_param('ssi', $obs, $facturas, $id);
        $stmt->execute();
        echo json_encode(['ok' => true]);
        break;

    default:
        http_response_code(404);
        echo json_encode(['error' => 'Acción no encontrada']);
}
$db->close();
?>