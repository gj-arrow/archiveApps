<?php
// Прокси распознавания для ru.homecatalog.garant.
// Спецификация: docs/superpowers/specs/2026-09-28-ai-proxy-php-design.md
//
// Ключи провайдеров лежат в ai-config.php. Исходник PHP по HTTP не отдаётся —
// сервер выполняет файл и возвращает только вывод, поэтому содержимое конфига
// недоступно извне. Это перестаёт быть верным, если рядом остались .bak/.old/~.

// На шэред-хостинге display_errors бывает On, и тогда любая warning дописывается
// к выводу: клиент получает HTML вместо JSON, а наружу уезжают пути на сервере.
// Отключаем до первого обращения к require. log_errors включаем принудительно:
// на части шэредов display_errors=0 и log_errors=0 стоят одновременно, и тогда
// все warning'и исчезают без следа — разбор «почему 503» превращается в гадание.
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
$GLOBALS['ai_proxy_started'] = microtime(true);

// Отдельный лог прокси. Раньше все записи уходили в общий error_log хостинга
// вперемешку с чужими ошибками сайта, и по ним нельзя было быстро увидеть
// картину запроса: что пришло, какие апстримы ответили и чем всё кончилось.
// Теперь каждый запрос пишется в logs/ai-proxy.log (каталог закрыт от HTTP
// через logs/.htaccess и правилом в корневом .htaccess). Лог в .gitignore.
define('AI_PROXY_LOG_FILE', __DIR__ . '/logs/ai-proxy.log');
// После 5 МБ текущий лог уходит в ai-proxy.log.1 (хранится одна копия),
// чтобы файл не рос бесконечно на шэред-хостинге.
define('AI_PROXY_LOG_MAX_BYTES', 5242880);

// Идентификатор запроса для связывания строк одного обращения. Статическая
// переменная живёт в пределах одного запроса PHP (web SAPI запускает новый
// процесс/контекст на каждый запрос), поэтому у одновременных обращений id разные.
function proxy_request_id() {
    static $id = '';
    if ($id === '') {
        $id = substr(sha1(uniqid((string)microtime(true), true)), 0, 8);
    }
    return $id;
}

// Одно значение для строки лога: без переводов строк, пробелов и управляющих
// символов, с обрезкой. Так запись остаётся одной строкой key=value даже
// если текст ошибки апстрима содержит многострочный ответ.
function proxy_log_clean($value, $limit = 240) {
    $value = (string)$value;
    // Маскируем всё, что похоже на ключ провайдера: апстримы любят печатать
    // в тексте ошибки «Incorrect API key provided: sk-…***…». В лог ключ,
    // даже маскированный, попадать не должен.
    $redacted = preg_replace('/(?:oc_)?sk[-_][^\s"\'<>]{4,}/', '[key]', $value);
    if (is_string($redacted)) {
        $value = $redacted;
    }
    $clean = preg_replace('/[\x00-\x1F\x7F\s]+/', '_', $value);
    if (!is_string($clean) || $clean === '') {
        return '-';
    }
    if (strlen($clean) > $limit) {
        $clean = substr($clean, 0, $limit) . '...';
    }
    return $clean;
}

// Дополнительные поля итоговой строки done (engine, task, error и т.п.).
function proxy_log_meta($key, $value) {
    if (!isset($GLOBALS['ai_proxy_meta']) || !is_array($GLOBALS['ai_proxy_meta'])) {
        $GLOBALS['ai_proxy_meta'] = array();
    }
    $GLOBALS['ai_proxy_meta'][(string)$key] = proxy_log_clean($value);
}

// Сброс полей прошлой попытки перед следующей: иначе ошибка первого маршрута
// осталась бы в итоговой строке done даже после успеха второго.
function proxy_log_unset(array $keys) {
    if (!isset($GLOBALS['ai_proxy_meta']) || !is_array($GLOBALS['ai_proxy_meta'])) {
        return;
    }
    foreach ($keys as $key) {
        unset($GLOBALS['ai_proxy_meta'][(string)$key]);
    }
}

/**
 * Короткая выжимка ошибки из тела апстрима: код, тип и сообщение провайдера.
 *
 * Нужна, чтобы по логу было видно, чем именно ответил апстрим (429 rate limit,
 * provider_unavailable, invalid model), а не только голый статус. Тело целиком
 * и успешный текст ответа в лог не попадают: политика обещает, что журналы не
 * содержат текстов. Значение обрезается и чистится от переводов строк.
 */
function proxy_body_error_summary($body) {
    if (!is_string($body) || trim($body) === '') {
        return '';
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        // Не-JSON (HTML-страница шлюза, текст ошибки прокси): берём только
        // начало, без тегов. Ключи вычищает proxy_log_clean.
        $text = trim(strip_tags(substr($body, 0, 400)));
        if ($text === '') {
            return '';
        }
        return 'err_raw=' . proxy_log_clean($text, 160);
    }
    $parts = array();
    $err = isset($decoded['error']) ? $decoded['error'] : null;
    if (is_array($err)) {
        if (isset($err['code']) && (is_string($err['code']) || is_numeric($err['code']))) {
            $parts[] = 'err_code=' . proxy_log_clean($err['code'], 60);
        }
        if (isset($err['metadata']['error_type']) && is_string($err['metadata']['error_type'])) {
            $parts[] = 'err_type=' . proxy_log_clean($err['metadata']['error_type'], 80);
        } elseif (isset($err['type']) && is_string($err['type'])) {
            $parts[] = 'err_type=' . proxy_log_clean($err['type'], 80);
        }
        if (isset($err['message']) && is_string($err['message'])) {
            $parts[] = 'err_msg=' . proxy_log_clean($err['message'], 160);
        }
    } elseif (is_string($err) && $err !== '') {
        $parts[] = 'err_msg=' . proxy_log_clean($err, 160);
    }
    if (empty($parts)) {
        if (isset($decoded['detail']) && (is_string($decoded['detail']) || is_array($decoded['detail']))) {
            $detail = is_string($decoded['detail']) ? $decoded['detail'] : json_encode($decoded['detail'], JSON_UNESCAPED_UNICODE);
            $parts[] = 'detail=' . proxy_log_clean($detail, 160);
        } elseif (isset($decoded['message']) && is_string($decoded['message'])) {
            $parts[] = 'msg=' . proxy_log_clean($decoded['message'], 160);
        }
    }
    return implode(' ', $parts);
}

// Путь для лога: только безопасные символы, без управляющих и кавычек.
// Иначе клиент мог бы дописать в файл свою строку через REQUEST_URI.
function proxy_clean_path($path) {
    if (!is_string($path)) {
        return '';
    }
    return preg_replace('/[^0-9A-Za-z._\/-]/', '', $path);
}

/**
 * Готовит каталог и файл лога до первого обращения к конфигу.
 *
 * error_log тоже переводим сюда: тогда PHP-предупреждения и фатальные ошибки
 * этого запроса попадают в тот же файл, а не в общий лог хостинга. Если
 * каталог недоступен для записи, оставляем штатный error_log как есть:
 * прокси из-за логов падать не должен.
 */
function proxy_log_init() {
    $dir = dirname(AI_PROXY_LOG_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (is_file(AI_PROXY_LOG_FILE) && @filesize(AI_PROXY_LOG_FILE) > AI_PROXY_LOG_MAX_BYTES) {
        @unlink(AI_PROXY_LOG_FILE . '.1');
        @rename(AI_PROXY_LOG_FILE, AI_PROXY_LOG_FILE . '.1');
    }
    if (!is_file(AI_PROXY_LOG_FILE)) {
        // Создаём файл заранее, чтобы выставить права до первой записи:
        // лог не содержит текстов и ключей, но IP в нём хэширован, и лишние
        // читатели на шэред-хостинге ему ни к чему.
        $created = @fopen(AI_PROXY_LOG_FILE, 'a');
        if ($created !== false) {
            @fclose($created);
            @chmod(AI_PROXY_LOG_FILE, 0600);
        }
    }
    $writable = (is_file(AI_PROXY_LOG_FILE) && is_writable(AI_PROXY_LOG_FILE))
        || (!is_file(AI_PROXY_LOG_FILE) && is_dir($dir) && is_writable($dir));
    if ($writable) {
        @ini_set('error_log', AI_PROXY_LOG_FILE);
    }
}

/**
 * Единственная точка записи в лог прокси.
 *
 * Одна запись — одна строка: переводы строк внутри сообщения заменяются
 * пробелом, иначе текст ошибки апстрима или клиентский путь мог бы подделать
 * строку лога. Если файл не пишется (права, диск), строка уходит в штатный
 * error_log, а не теряется.
 */
function proxy_log($message) {
    $line = '[' . date('Y-m-d H:i:s') . '] [' . proxy_request_id() . '] '
        . preg_replace('/[\r\n]+/', ' ', (string)$message) . "\n";
    $written = @file_put_contents(AI_PROXY_LOG_FILE, $line, FILE_APPEND | LOCK_EX);
    if ($written === false) {
        @error_log('ai_proxy log_fallback ' . trim($line));
    }
}

/**
 * Итог каждого обращения: даже если ветка вышла через respond_json или exit,
 * shutdown-обработчик добавит строку done со статусом и длительностью.
 * Фатальную ошибку PHP тоже фиксируем — иначе при пустом 500 непонятно,
 * что именно упало.
 */
function proxy_log_shutdown() {
    $method = '';
    if (isset($_SERVER['REQUEST_METHOD'])) {
        $method = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)$_SERVER['REQUEST_METHOD']));
    }
    $path = '';
    if (isset($_SERVER['REQUEST_URI'])) {
        $parsed = parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $path = proxy_clean_path(is_string($parsed) ? $parsed : '');
    }
    $status = (int)http_response_code();
    if ($status <= 0) {
        $status = 200;
    }
    $ms = 0;
    if (isset($GLOBALS['ai_proxy_started'])) {
        $ms = (int)round((microtime(true) - (float)$GLOBALS['ai_proxy_started']) * 1000);
    }
    $extra = '';
    $last = error_get_last();
    if (is_array($last) && isset($last['type'])
        && in_array($last['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
        $msg = isset($last['message']) ? (string)$last['message'] : 'fatal';
        $extra .= ' fatal=' . proxy_log_clean($msg, 300);
    }
    if (isset($GLOBALS['ai_proxy_meta']) && is_array($GLOBALS['ai_proxy_meta'])) {
        foreach ($GLOBALS['ai_proxy_meta'] as $key => $value) {
            $extra .= ' ' . $key . '=' . ((string)$value === '' ? '-' : (string)$value);
        }
    }
    proxy_log(sprintf(
        'done method=%s path=%s status=%d ms=%d%s',
        $method === '' ? '-' : $method,
        $path === '' ? '-' : $path,
        $status,
        $ms,
        $extra
    ));
}

proxy_log_init();
register_shutdown_function('proxy_log_shutdown');

define('AI_PROXY_CONFIG', require __DIR__ . '/ai-config.php');

// Потолок апстрима для движка без собственного слайса. Все боевые движки
// берут ENGINE_TIMEOUT ниже, а не это число.
const UPSTREAM_TIMEOUT = 28;
const CONNECT_TIMEOUT = 8;
// Бюджеты движков цепочки: клиент шлёт один запрос и ждёт цепочку целиком,
// поэтому движки получают свои слайсы, а не долю дележа route_timeout.
// Запас до потолка приложения — на пересборку тела и передачу ответа.
//
// Ключ здесь — имя движка, а не его позиция в цепочке. Порядок цепочки
// держит путь /ai/v1 и ЗАВИСИТ ОТ ЗАДАЧИ:
// image — local -> opencode -> openrouter; text — openrouter (25 с), повтор
// openrouter (25 с), затем opencode (10 с) в общем бюджете 60 с.
// Перестановка движков трогает только сборку фаз ниже.
//
// Числа держатся в паре с потолком RecognitionService.overallTimeout:
// сумма ENGINE_TIMEOUT (13+43+13 = 69) + запас 11 с = 80. Поднять одно молча
// нельзя — приложение срежет ответ раньше, чем прокси его отдаст.
//
// Текстовая задача (task=text): общий бюджет TEXT_TOTAL_TIMEOUT = 60 с,
// клиент Recall ждёт 70 с (потолок §4.2 ≤ 70 с). Схема: первая попытка
// openrouter 25 с, при неудаче повтор туда же ещё 25 с, затем opencode
// на оставшиеся 10 с. Повтор нужен, потому что :free-пул OpenRouter бывает
// занят или отвечает таймаутом; две попытки подряд переживают одиночный
// сбой, не отдавая запрос в opencode с его десятью секундами.
//
// Делёж route_timeout на боевые движки больше не действует: build_routes()
// везёт 'budget' => engine_timeout($engine, $task) в каждом маршруте, а
// фазы текстовой задачи дополнительно ограничены общим дедлайном.
// Поэтому цепочка моделей внутри одного движка (models[] в ai-config.php)
// даёт модели остаток бюджета фазы, и добавлять модели можно без ущерба
// для первой - как и сделано в 2026-10.
//
// Что реально стоит помнить: бюджет на движок, не на запрос. Павший хост
// съедает его один раз и уходит в паузу, а отказ уровня модели приходит
// как 400 и паузу не ставит - такие попытки дешёвые. Длинная цепочка
// опасна только если залипает на каждом маршруте по полному бюджету.
const ENGINE_TIMEOUT = array('local' => 13, 'opencode' => 43, 'openrouter' => 13);
// Бюджет текстовой задачи и слайсы её фаз: openrouter 25 с + повтор
// openrouter 25 с + opencode 10 с = 60 с.
const TEXT_TOTAL_TIMEOUT = 60;
const TEXT_OPENROUTER_TIMEOUT = 25;
const TEXT_OPENCODE_TIMEOUT = 10;
// Запасной список бесплатных диалоговых моделей openrouter для текстовой
// задачи (флаг task=text в теле запроса, см. provider_models). Диалоговому
// приложению хватит :free, распознаванию нужны зрячие модели из 'models'.
// Подразумевается, что боевой список живёт в ai-config.php ('models_text'
// у провайдера openrouter) — он и правится; id-шники :free меняются, список
// здесь только спасает конфиг, о текстовой задаче не знающий. Первая —
// автороутинг OpenRouter: сам выбирает любую доступную бесплатную модель.
// Проверено живьём по русскому диалоговому промпту 2026-10: автороутинг
// и оба nemotron отвечают содержательно за 1.5-4 с.
const TEXT_OPENROUTER_FALLBACK_MODELS = array(
    'openrouter/free',
    'nvidia/nemotron-3.5-lightning:free',
    'nvidia/nemotron-3-ultra-550b-a55b:free',
);
const MAX_BODY_BYTES = 8388608;
// Лимит поднят решением владельца с 6 до 30: за одним публичным IP мобильного
// оператора сидят сотни абонентов, и 6 в минуту доставалось бы примерно трём
// чекам на весь сегмент.
const RATE_LIMIT_PER_MINUTE = 30;

// Локальная модель отвечает за ~4 с, но на холодной загрузке и под нагрузкой
// от ПК владельца бывает и 10. Взят с запасом: это единственный движок,
// после которого цепочка всё равно идёт дальше, а не возвращается клиенту.
// Сколько провайдер лежит в паузе после неудачи. За это время его не опрашиваем
// и уходим к следующему сразу, не тратя клиентский бюджет на ожидание.
// 30с - компромисс: холодная локалка успевает прогреться и вернуться в строй
// быстро, а реально лёгший хост не заставляет ждать полный таймаут подряд.
const PROVIDER_COOLDOWN = 30;
// Сколько живёт отметка «локальный движок доступен» от ПК владельца.
//
// Механика: выключенный ПК не может сообщить серверу, что он выключен, — об
// этом узнают только постфактум, по отсутствию отметки. ПК при старте шлёт
// один POST, дальше подтверждает его каждые несколько минут. Пока подтверждения
// идут — движок считается живым и работает без задержки; как только они
// прекратились, проходит TTL и движок пропускается мгновенно.
//
// TTL заметно больше интервала подтверждения, а не наоборот: пара пропущенных
// пингов из-за сна ноутбука или потери сети не должна выкидывать живой движок и
// заставлять ждать полный таймаут там, где всё работает.
const LOCAL_ALIVE_TTL = 900;
// Возраст файла счётчика, после которого он считается мусором. Окно счётчика —
// минута, и новое окно стартует с нуля, не читая прежнее состояние, то есть
// файл старше часа не прочитает ни один будущий запрос.
const RATE_STALE_AFTER = 3600;

function respond_json($status, array $body) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

// Отказ самого прокси обязан попадать в лог. Запись апстрима выше пишется по
// каждому дошедшему до cURL запросу, а 404/405/413/400/429 ответа не имеют и
// в логе не видны совсем. У публичного эндпоинта единственный контроль затрат —
// лимит по IP, и без этих строк нельзя отличить «клиент увидел 429» от «клиент
// не пришёл»: второй случай не оставляет следов нигде. В лог уходят engine,
// путь, код и имя ошибки; IP хэшируется, как и в основной записи, значения,
// тела и заголовки не пишутся. Путь чистится от непечатаемых символов, иначе
// клиент дописал бы в лог свою строку.
function log_reject($engine, $path, $status, $error) {
    $clean_path = proxy_clean_path((string)$path);
    proxy_log_meta('engine', ((string)$engine === '') ? '-' : (string)$engine);
    proxy_log_meta('error', (string)$error);
    proxy_log(sprintf(
        'reject engine=%s path=%s status=%d reason=%s',
        ((string)$engine === '') ? '-' : (string)$engine,
        ($clean_path === '') ? '-' : $clean_path,
        (int)$status,
        preg_replace('/[\r\n]+/', ' ', (string)$error)
    ));
}

/**
 * Настоящий IP клиента.
 *
 * Сайт стоит за Cloudflare, поэтому REMOTE_ADDR - это адрес edge-сервера, а не
 * пользователя. Считать лимит по нему нельзя: тогда все пользователи делят
 * один счётчик, и 31-й запрос получает 429.
 *
 * CF-Connecting-IP берём только если запрос действительно пришёл от Cloudflare.
 * Иначе любой желающий подставит заголовок и обойдёт лимит.
 */
define('CF_EDGE_RANGES', array(
    '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
    '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
    '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
    '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
));

function ip_in_ranges($ip, $ranges) {
    $packed = @inet_pton($ip);
    if ($packed === false) {
        return false;
    }
    foreach ($ranges as $cidr) {
        list($net, $bits) = explode('/', $cidr, 2);
        $netPacked = @inet_pton($net);
        if ($netPacked === false || strlen($netPacked) !== strlen($packed)) {
            continue;
        }
        $bits = (int)$bits;
        if ($bits <= 0) {
            return true;
        }
        // Сравниваем побитово: достаточно первых ceil(bits/8) байт + маска хвоста
        $fullBytes = intdiv($bits, 8);
        $restBits = $bits % 8;
        if ($fullBytes > 0 && strncmp($packed, $netPacked, $fullBytes) !== 0) {
            continue;
        }
        if ($restBits > 0) {
            $mask = chr((0xFF << (8 - $restBits)) & 0xFF);
            if (($packed[$fullBytes] & $mask) !== ($netPacked[$fullBytes] & $mask)) {
                continue;
            }
        }
        return true;
    }
    return false;
}

/**
 * Список попыток: провайдер -> перечень моделей.
 *
 * Основной провайдер идёт со своей цепочкой моделей, потом запасные. Модели в
 * цепочке нужны потому, что у провайдера пропадает отдельная модель (снимают,
 * лимиты, перегрузка), и тогда клиент получает 503 вместо результата: с
 * единственной моделью запасного нет. У OpenCode Go /models отдаёт 30 позиций,
 * но наличие в списке не значит, что модель принимает картинку - часть
 * отвечает 400 на image_url, поэтому перебор идёт вслепую и по коду ответа.
 */
/**
 * Электрический размыкатель на провайдера.
 *
 * Зачем. Без него цепочка линейная: запрос уходит на opencode.ai, тот
 * молчит, и клиент ждёт полный таймаут, прежде чем мы вообще узнаем, что
 * провайдер лежит. Измерения показывали 22с на удачный opencode и 37с на
 * цепочку, ушедшую в openrouter только после истечения таймаута. Владелец
 * просил переключаться сразу, не дожидаясь.
 *
  * После неудачи провайдер пропускается на PROVIDER_COOLDOWN секунд: запрос
  * уходит к следующему без потери времени. Это работает со второго запроса -
  * первый по определению платит таймаут, узнать о падении иначе нельзя.
  *
  * Исключение — медленная локалка (только движок local): израсходован почти
  * весь бюджет, но хост жив. Чаще всего это холодная модель, которая к
  * следующему запросу уже прогрета, — пауза её не касается, см. ниже.
 *
 * Состояние в sys_get_temp_dir(), тем же способом, что счётчик rate-limit,
 * и с тем же суффиксом от предсказуемого имени каталога. Записи по хостам
 * провайдеров, а не по ip и не по ключам: ключ в имени не участвует.
 */
// rate_state_suffix() объявлена ниже по файлу, чем здесь нужно, - PHP для
// функций это допускает (подъём объявления есть на этапе выполнения файла),
// но вызовы идут только во время обработки запроса, когда все функции уже
// объявлены. Порядок в файле оставлен как есть ради истории правок.

function provider_state_file($host) {
    $token = rate_state_suffix();
    return rtrim(sys_get_temp_dir(), '/\\') . '/garant-ai-prov-' . $token . '-' . substr(sha1((string)$host), 0, 16) . '.ts';
}

/**
 * Провайдер на паузе? Возвращает время, когда пауза кончится (unix ts).
 * Второй элемент - признак «все маршруты на паузе, надо попробовать хоть один».
 */
function provider_in_cooldown($host, &$allCooling) {
    $allCooling = false;
    $f = provider_state_file($host);
    $raw = @file_get_contents($f);
    if ($raw === false || $raw === '') {
        return 0;
    }
    $until = (int)trim($raw);
    if ($until <= time()) {
        @unlink($f);
        return 0;
    }
    $allCooling = true;
    return $until;
}

function provider_mark_failure($host) {
    $until = time() + PROVIDER_COOLDOWN;
    $f = provider_state_file($host);
    $h = @fopen($f, 'w');
    if ($h === false) {
        return;
    }
    @fwrite($h, (string)$until);
    @fflush($h);
    @flock($h, LOCK_UN);
    @fclose($h);
}

function provider_mark_success($host) {
    @unlink(provider_state_file($host));
}

/**
 * Живость локального движка: отметка от ПК владельца.
 *
 * Зачем. Пауза PROVIDER_COOLDOWN экономит таймаут со второго запроса, но
 * первый после окна всё равно платит полные 13 с, а пачка одновременных
 * запросов успевает разлететься до того, как пауза появится. Когда локальный
 * движок выключен намеренно и временно, ждать таймаут незачем: нужен
 * мгновенный переход на следующий шаг, то есть 503 без похода в сеть.
 *
 * Раньше здесь стоял ручной выключатель — файл-метка, которую владелец
 * создавал и удалял руками. У владельца нет SSH, значит файл нечем создать,
 * и та схема была неисполнимой на практике: выключить движок можно, включить
 * обратно нельзя. Поэтому отметку шлёт сам ПК: при старте и дальше раз в
 * несколько минут.
 *
 * Состояние — время последнего подтверждения в sys_get_temp_dir(), тем же
 * способом и с тем же суффиксом от ключа, что счётчик rate-limit: вне
 * веб-рута, соседний аккаунт на шаре имя не угадает. Значение читается как
 * целое unix-время, а не как время изменения файла: mtime переживает
 * перенос файла между аккаунтами и может оказаться старше содержимого.
 *
 * Отсутствие отметки и есть «движка нет», и для локального это единственный
 * способ узнать о выключенном ПК: сам выключенный компьютер сообщить о
 * выключении не может. Облачные движки живут всегда и отметки не ждут, иначе
 * перезагрузка ПК владельца выключила бы весь резерв.
 */
function local_alive_file() {
    $token = rate_state_suffix();
    return rtrim(sys_get_temp_dir(), '/\\') . '/garant-ai-local-alive-' . $token . '.ts';
}

function local_alive() {
    $raw = @file_get_contents(local_alive_file());
    if (!is_string($raw) || $raw === '') {
        return false;
    }
    $seen = (int)trim($raw);
    if ($seen <= 0) {
        return false;
    }
    return (time() - $seen) < LOCAL_ALIVE_TTL;
}

function local_mark_alive() {
    return @file_put_contents(local_alive_file(), (string)time()) !== false;
}

/**
 * Движок не обслуживается сейчас: клиент получит быстрый 503 и уйдёт на
 * следующий шаг цепочки, не тратя ни секунды на сеть.
 *
 * Только движок из закрытого списка $engines: имя приходит не от клиента, но
 * проверка делает галочку бесполезной для любого мусора в имени.
 */
function engine_inactive($engine) {
    $known = array('local', 'opencode', 'openrouter', 'external');
    if (!in_array((string)$engine, $known, true)) {
        return false;
    }
    if ((string)$engine === 'local') {
        return !local_alive();
    }
    return false;
}

/**
 * Конфиг движка из ai-config.php. isset, а не прямая выборка: отсутствие
 * секции должно давать внятный 503 с записью в лог, а не notice и молчаливый
 * обрыв дальше по коду. Форма $config ничем не гарантирована: смена формы
 * конфига дала бы notice'ы и молчаливый 503 без диагностики. Проверяем
 * обязательные поля явно, логируем имена недостающих (не значения — там
 * ключ провайдера). Битый движок пропускается, а не роняет всю цепочку.
 */
function engine_config($engine) {
    $config = isset(AI_PROXY_CONFIG[$engine]) ? AI_PROXY_CONFIG[$engine] : null;
    $required = ((string)$engine === 'local')
        ? array('url', 'key', 'model', 'num_ctx')
        : array('url', 'key', 'model');
    $missing = array();
    if (!is_array($config)) {
        $missing[] = 'engine_section';
    } else {
        foreach ($required as $field) {
            if (!isset($config[$field]) || $config[$field] === '') {
                $missing[] = $field;
            }
        }
    }
    if (!empty($missing)) {
        proxy_log_meta('error', 'config_invalid');
        proxy_log(sprintf(
            'config_invalid engine=%s missing=%s',
            $engine,
            implode(',', $missing)
        ));
        return null;
    }
    return $config;
}

/**
 * Список моделей провайдера под задачу.
 *
 * Распознавание (task=image или флаг отсутствует — так работают все
 * существующие приложения) идёт по 'models': там зрячие модели, отобранные
 * под чеки. Текстовая задача (task=text — диалоговые приложения) сначала
 * смотрит 'models_text', если он задан; движку openrouter без 'models_text'
 * подставляется запасной список бесплатных моделей: для текста openrouter —
 * основной движок, и платить за диалог платным резервом из 'models' не нужно.
 *
 * @return array непустой список имён моделей или пустой массив, если
 *              провайдер моделей не задал вовсе.
 */
function provider_models($p, $engine, $task) {
    if ((string)$task === 'text'
        && isset($p['models_text']) && is_array($p['models_text'])
        && !empty($p['models_text'])) {
        return $p['models_text'];
    }
    if ((string)$task === 'text'
        && (string)$engine === 'openrouter'
        && !isset($p['models_text'])) {
        return TEXT_OPENROUTER_FALLBACK_MODELS;
    }
    if (isset($p['models']) && is_array($p['models']) && !empty($p['models'])) {
        return $p['models'];
    }
    if (isset($p['model']) && $p['model'] !== '') {
        return array($p['model']);
    }
    return array();
}

function build_routes($engine, $task, $ignoreCooldown = false) {
    // Недоступный движок не строит маршрутов вообще: цепочка идёт дальше,
    // не тратя ни секунды на сеть.
    if (engine_inactive($engine)) {
        proxy_log(sprintf('engine_inactive engine=%s', $engine));
        return array();
    }
    $config = engine_config($engine);
    if ($config === null) {
        return array();
    }
    $providers = array();
    if (isset($config['providers']) && is_array($config['providers']) && !empty($config['providers'])) {
        $providers = $config['providers'];
    } else {
        $providers[] = array(
            'url' => $config['url'],
            'key' => $config['key'],
            'models' => array($config['model']),
            // Отдельный список моделей текстовой задачи: у провайдеров из
            // $config он тоже может быть задан (см. provider_models).
            'models_text' => isset($config['models_text']) ? $config['models_text'] : null,
            // num_ctx пробрасываем дальше: движок один, но маршрутом на шаге
            // opencode может оказаться именно он, и лимит контекста обязан
            // уйти с этим маршрутом, а не с именем движка.
            'num_ctx' => isset($config['num_ctx']) ? $config['num_ctx'] : null,
        );
    }

    $routes = array();
    // Сколько провайдеров пропущено из-за паузы, а не по другой причине.
    // Различение нужно для аварийного перебора в конце функции: он существует
    // на случай битого состояния, и пропуск по паузе — не битое состояние.
    $skippedCooling = 0;
    foreach ($providers as $p) {
        if (!isset($p['url'], $p['key']) || $p['url'] === '' || $p['key'] === '') {
            continue;
        }
        $models = provider_models($p, $engine, $task);
        if (empty($models)) {
            continue;
        }
        $host = parse_url($p['url'], PHP_URL_HOST);
        $needsSession = (strpos((string)$host, 'opencode') !== false);
        // Метка канала для клиента: 'primary' - основной провайдер, 'fallback' -
        // резервный. Это не имя провайдера и не модель, поэтому утечки в ответе
        // не происходит: тело по-прежнему пересобирается, model отбрасывается.
        // Нужно приложению, чтобы показать пользователю, каким каналом пришёл
        // результат. Значение - из закрытого списка, не из пользовательского
        // ввода, поэтому в заголовок попасть произвольная строка не может.
        $label = isset($p['label']) ? (string)$p['label'] : 'primary';
        if ($label !== 'fallback' && $label !== 'primary') {
            $label = 'primary';
        }
        // Цепочкой моделей одного провайдера идём только если провайдер не на
        // паузе. Пауза на провайдера, а не на модель: если хост лежит, то лежат
        // все его модели, и перебирать их бессмысленно - это и есть те самые
        // лишние таймауты.
        //
        // Текстовая цепочка обходит паузу ($ignoreCooldown): у неё жёсткий
        // план фаз 25+25+10, и пропуск openrouter из-за прошлой паузы отменил
        // бы весь её смысл. Распознавание (image) паузу уважает как раньше.
        $cooling = false;
        if (!$ignoreCooldown) {
            provider_in_cooldown($host, $cooling);
        }
        // Провайдер на паузе и провайдер всего один: идти к нему нельзя, иначе
        // пауза не сэкономит ничего. У боевых движков провайдер ровно один, и
        // прежнее array($models[0]) для них было полным маршрутом — то есть
        // размыкатель на паузе не срабатывал ни разу. Теперь цепочка пуста, и
        // клиент получает быстрый 503 и уходит на следующий шаг сам.
        //
        // У легаси-движка external провайдеров два, там поведение прежнее:
        // первый упавший не вычеркивается, цепочку до конца перебирают.
        if ($cooling && count($providers) === 1) {
            $skippedCooling++;
            proxy_log(sprintf(
                'provider_cooling_skip engine=%s host=%s cooldown=%d',
                $engine,
                $host,
                PROVIDER_COOLDOWN
            ));
            continue;
        }
        $models = $cooling ? array($models[0]) : $models;
        foreach ($models as $m) {
            $routes[] = array(
                'url' => upstream_chat_completions_url($p['url']),
                'key' => $p['key'],
                'model' => (string)$m,
                'host' => (string)$host,
                'label' => $label,
                'engine' => (string)$engine,
                'needs_session' => $needsSession,
                // num_ctx едет с маршрутом, а не берётся из $engine: на шаге
                // opencode маршрутом может оказаться локальный провайдер, и
                // его лимит контекста должен уйти вместе с ним. Поле необяза-
                // тельное — у облачных провайдеров его нет.
                'num_ctx' => isset($p['num_ctx']) && $p['num_ctx'] !== ''
                    ? (int)$p['num_ctx']
                    : null,
                // Свой бюджет маршрута вместо дележа route_timeout: два
                // маршрута в цепочке не должны делить 28 с пополам, от этого
                // opencode historically срезался на 12 с при живых 20-26.
                'budget' => (int)engine_timeout($engine, $task),
            );
        }
    }
    // Если на паузе оказались все провайдеры, цепочка пуста и клиент получит
    // 503, хотя на самом деле все могли ожить. В этом случае снимаем паузу с
    // первого и пробуем его: лучше один таймаут, чем ложное «всё недоступно».
    //
    // Исключение — когда пустота вызвана самой паузой (skippedCooling). Тогда
    // состояние не битое, оно говорит ровно то, что должно: провайдер лежит.
    // Пробник здесь означал бы ровно то, от чего пауза и защищает, — полный
    // таймаут на упавшем хосте, только теперь гарантированно для каждого
    // запроса в окне паузы, а не для первого. Метку в лог кладём, иначе
    // «всё недоступно» и «лежит провайдер» выглядят в логе одинаково.
    if (empty($routes) && !empty($providers) && $skippedCooling === 0) {
        $first = $providers[0];
        if (isset($first['url'], $first['key']) && $first['url'] !== '' && $first['key'] !== '') {
            provider_mark_success(parse_url($first['url'], PHP_URL_HOST));
            $host = parse_url($first['url'], PHP_URL_HOST);
            $models = provider_models($first, $engine, $task);
            if (empty($models)) {
                $models = array('');
            }
            $routes[] = array(
                'url' => upstream_chat_completions_url($first['url']),
                'key' => $first['key'],
                'model' => (string)$models[0],
                'host' => (string)$host,
                'label' => 'primary',
                'engine' => (string)$engine,
                'needs_session' => (strpos((string)$host, 'opencode') !== false),
                'num_ctx' => isset($first['num_ctx']) && $first['num_ctx'] !== ''
                    ? (int)$first['num_ctx']
                    : null,
                'budget' => (int)engine_timeout($engine, $task),
            );
            proxy_log('all_providers_cooling forced_probe host=' . $host);
        }
    }
    return $routes;
}

/**
 * Бюджет на одну попытку для маршрутов без собственного 'budget' (легаси-
 * дележ). Боевые движки получают свой 'budget' в build_routes(), а фазы
 * текстовой цепочки дополнительно ограничены общим дедлайном, поэтому сюда
 * не попадают.
 */
function route_timeout($attempt, $total) {
    if ($total <= 1) {
        return UPSTREAM_TIMEOUT;
    }
    // Дележ оставлен для легаси-цепочек: сумма таймаутов обязана уложиться
    // в клиентский лимит с запасом на передачу ответа.
    //
    // Доли не равные: основной провайдер отвечает чаще и медленнее (замеры
    // opencode давали от 4 до 23 секунд), поэтому он получает двойную долю.
    // Резервные делят остаток поровну.
    //
    // Раньше здесь вычиталась доля из полного UPSTREAM_TIMEOUT: первая
    // попытка забирала все 28 секунд, а на трёх маршрутах сумма доходила до
    // 69с. Клиент отваливался по своему таймауту, не дождавшись второго
    // провайдера, - цепочка не работала вовсе.
    $budget = (int)floor(UPSTREAM_TIMEOUT * 0.9);
    if ($attempt <= 1) {
        $share = (int)floor($budget * 2 / ($total + 1));
    } else {
        $share = (int)floor($budget / ($total + 1));
    }
    if ($share < 2) {
        $share = 2;
    }
    return $share;
}

/**
 * Бюджет движка с одним маршрутом. Неизвестный движок — полный
 * UPSTREAM_TIMEOUT: лучше лишний шанс, чем ложное «всё недоступно».
 *
 * Текстовая задача получает свои слайсы: openrouter 25 с на попытку (повтор
 * даёт фаза цепочки), opencode 10 с. Остальные движки (local) сохраняют
 * ENGINE_TIMEOUT.
 */
function engine_timeout($engine, $task = 'image') {
    if ((string)$task === 'text') {
        if ((string)$engine === 'openrouter') {
            return (int)TEXT_OPENROUTER_TIMEOUT;
        }
        if ((string)$engine === 'opencode') {
            return (int)TEXT_OPENCODE_TIMEOUT;
        }
    }
    if (isset(ENGINE_TIMEOUT[$engine])) {
        return (int)ENGINE_TIMEOUT[$engine];
    }
    return UPSTREAM_TIMEOUT;
}

/**
 * Сколько целых секунд ещё осталось до дедлайна (null — дедлайна нет).
 * Округление вверх: при старте фазы ровно у границы floor съел бы секунду
 * и превратил бы «оставшиеся 10 с» opencode в 9 с из-за миллисекунд,
 * потраченных на предыдущие фазы. Дробный хвост в доли секунды сверх
 * бюджета безопасен — клиент ждёт 70 с при цепочке 60 с.
 */
function deadline_seconds_left($deadline) {
    if ($deadline === null) {
        return null;
    }
    $left = (int)ceil((float)$deadline - microtime(true));
    return ($left > 0) ? $left : 0;
}

function client_ip() {
    $remote = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
    $fromCf = isset($_SERVER['HTTP_CF_CONNECTING_IP']) ? trim((string)$_SERVER['HTTP_CF_CONNECTING_IP']) : '';

    if ($fromCf !== '' && $remote !== '' && ip_in_ranges($remote, CF_EDGE_RANGES)) {
        $candidate = @inet_pton($fromCf);
        if ($candidate !== false) {
            return $fromCf;
        }
    }
    // Запрос пришёл не из Cloudflare: доверяем заголовку нельзя, берём сокет.
    return ($remote === '') ? '0.0.0.0' : $remote;
}

// Случайная hex-строка фиксированной длины без внешних библиотек.
// openssl_random_pseudo_bytes есть с PHP 5.3; если расширения нет — mt_rand.
// Значение не выводится из входа запроса: ни из IP, ни из заголовков, ни из тела.
function random_hex($chars) {
    $hex = '';
    if (function_exists('openssl_random_pseudo_bytes')) {
        $raw = @openssl_random_pseudo_bytes($chars, $strong);
        if (is_string($raw) && strlen($raw) === $chars) {
            $hex = bin2hex($raw);
        }
    }
    if ($hex === '') {
        for ($i = 0; $i < $chars * 2; $i++) {
            $hex .= dechex(mt_rand(0, 15));
        }
    }
    return $hex;
}

// Идентификатор сессии для заголовка x-opencode-session. Формат 8-4-4-4-12,
// то есть UUID-подобный. Значение, присланное клиентом, берётся как есть,
// но только если оно выглядит как токен: иначе генерируем своё. Проверка
// нужна ещё и потому, что строка уходит в CURLOPT_HTTPHEADER дословно, то есть
// это единственное место, где вход клиента попадает в исходящий заголовок.
function opencode_session_id($incoming) {
    $given = isset($incoming) ? trim((string)$incoming) : '';
    if ($given !== '' && preg_match('/^[A-Za-z0-9._-]{1,128}$/', $given)) {
        return $given;
    }
    $hex = random_hex(16);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}

// Нормализация базы провайдера в эндпоинт chat/completions. В ai-config.php
// лежит БАЗА ('https://aislave.win', 'https://opencode.ai/zen/go'), а не путь:
// приложение дописывает его само в AiShared.chatCompletionsUrl
// (parsed_receipt.dart:333-337) — полный эндпоинт как есть, /v1 плюс
// /chat/completions, иначе плюс /v1/chat/completions. Без этого запрос ушёл бы
// на корень провайдера, тот ответил бы 404, клиент превратил бы его в badModel,
// а badModel не ретраится — и цепочка фолбэка на этом оборвалась бы.
// ОБЯЗАНА ОСТАВАТЬСЯ В СОГЛАСИИ С chatCompletionsUrl приложения: при смене
// правил там править и здесь. substr+strlen вместо str_ends_with — тот
// доступен только с PHP 8.0. Хвостовой слэш срезаем, чтобы не склеить '//'.
function upstream_chat_completions_url($base) {
    $url = rtrim((string)$base, '/');
    if ($url === '') {
        return $url;
    }
    $full = '/chat/completions';
    $v1 = '/v1';
    if (substr($url, -strlen($full)) === $full) {
        return $url;
    }
    if (substr($url, -strlen($v1)) === $v1) {
        return $url . $full;
    }
    return $url . $v1 . $full;
}

// Токен-бакет на фиксированном окне в минуту. Состояние вне веб-рута, чтобы
// не отдаваться по HTTP. Не смогли завести счёт — не блокируем пользователя.
// Каждый отказ пишется в лог: иначе мёртвый лимит неотличим от рабочего и
// сайт молча принимает неограниченное число платных запросов. В лог уходит
// только имя причины, без IP, без счётчиков и без значений состояния.
// Суффикс $token приходит из rate_state_suffix() и постоянен между запросами —
// иначе каждый запрос получил бы свой пустой каталог и счётчик никогда не рос.
function rate_limited($ip, $token) {
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/garant-ai-rate-' . $token;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        proxy_log('rate_limit_unavailable reason=mkdir');
        return false;
    }
    $file = $dir . '/' . substr(sha1($ip), 0, 16) . '.json';
    // Чтение, проверка и запись идут под одной эксклюзивной блокировкой.
    // Раньше блокировка была только на записи, а чтение и проверка шли вне неё:
    // N одновременных запросов с одного IP читали один и тот же count, все
    // проходили и все писали count+1, то есть пачка считалась за один запрос и
    // потолок обходился полностью. Режим 'c+' создаёт файл, если его нет, и
    // не обрезает существующий, поэтому исчезает и гонка на создании.
    $fh = @fopen($file, 'c+');
    if ($fh === false) {
        proxy_log('rate_limit_unavailable reason=fopen');
        return false;
    }
    if (!@flock($fh, LOCK_EX)) {
        fclose($fh);
        proxy_log('rate_limit_unavailable reason=flock');
        return false;
    }
    // Уборка мусора — под той же блокировкой и до чтения состояния, но уже после
    // успешного открытия счётчика: на отказных путях выше каталога может ещё
    // не быть, и убирать там нечего.
    rate_cleanup_stale($dir);
    $raw = stream_get_contents($fh);
    $state = json_decode((string)$raw, true);
    $now = time();
    $start = $now;
    $count = 0;
    if (is_array($state)) {
        $start = isset($state['start']) ? (int)$state['start'] : $now;
        $count = isset($state['count']) ? (int)$state['count'] : 0;
    }
    if ($now - $start >= 60) {
        $start = $now;
        $count = 0;
    }
    if ($count >= RATE_LIMIT_PER_MINUTE) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return true;
    }
    rewind($fh);
    ftruncate($fh, 0);
    $next = json_encode(array('start' => $start, 'count' => $count + 1));
    $written = is_string($next) ? @fwrite($fh, $next) : false;
    if (!is_int($written) || $written < strlen($next)) {
        // Частичная запись оставляет битое состояние, но блокировать нельзя:
        // ложный 429 хуже пропуска. Дальше json_decode вернёт не-массив и счётчик
        // начнёт окно заново.
        proxy_log('rate_limit_unavailable reason=write');
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return false;
}

// Уборка старых файлов счётчиков. Имя файла — это sha1 адреса, а за одним
// публичным IP мобильного оператора сидят сотни абонентов, и IPv6 выдаёт
// временные адреса каждому новому соединению: на шэред-хостинге это тысячи
// файлов в час, и иноды кончаются. Состояние в них живёт меньше минуты по
// определению — новое окно стартует с нуля, — поэтому в каталоге счётчиков
// нечего терять и всё старше RATE_STALE_AFTER можно удалить.
//
// Сама уборка не чаще раза в минуту: обход каталога на каждый запрос стоит
// дороже, чем он экономит. Время последней уборки лежит в отдельном файле-метке
// в том же каталоге. В отличие от суффикса state-каталога такая метка уместна
// на диске: в ней лежит только время, секрета она не содержит, а имя
// предсказуемо и безобидно. Всё под @ — чужая ошибка прав или чтения не должна
// ломать запрос, тем более что сам лимит при отказе уборки остаётся целым.
// Метку '.gc-at' точка и расширение без .json отсекают от удаления: файлы
// счётчиков всегда заканчиваются на '.json'.
function rate_cleanup_stale($dir) {
    $stamp_file = $dir . '/.gc-at';
    $now = time();
    $raw = @file_get_contents($stamp_file);
    if (is_string($raw)) {
        $last = (int)$raw;
        if ($last > 0 && ($now - $last) < 60) {
            return;
        }
    }
    // Метка времени обновляется до обхода: если обход не удастся, повтор
    // попробует через минуту, а не на каждом запросе.
    @file_put_contents($stamp_file, (string)$now);
    $names = @scandir($dir);
    if (!is_array($names)) {
        return;
    }
    foreach ($names as $name) {
        if (substr($name, -5) !== '.json') {
            continue;
        }
        $path = $dir . '/' . $name;
        if (!@is_file($path)) {
            continue;
        }
        $mtime = @filemtime($path);
        if ($mtime === false || ($now - $mtime) < RATE_STALE_AFTER) {
            continue;
        }
        @unlink($path);
    }
}

// Суффикс каталога состояния счётчика. Ровно 16 символов из [0-9a-f]: ни
// разделителя пути, ни печатаемого символа, ни чего-либо, что можно вывести из
// IP, заголовков или тела запроса. Считается на каждый запрос, но ничего не
// хранит: hash_hmac есть с PHP 5.1.2, substr — всегда, то есть и на 5.6, и на
// 8.1 выходит одно и то же.
//
// Стабильность и неугадываемость тут не противоречие, а два требования к
// одному значению. Стабильность даёт то, что значение — чистая функция от
// seed, а не свежая случайность на запрос: считай его заново — каждый запрос
// получает новый пустой каталог, счёт в нём всегда 0, порог 30 не срабатывает
// никогда, а в общем tmpdir копится каталог на запрос (43 200 в сутки с
// одного адреса).
//
// seed — ключ внешнего провайдера из ai-config.php, иначе __FILE__. Гадать имя
// каталога по сути бессмысленно: соседний аккаунт на шэре, умеющий писать в
// общий tmpdir, умеет и прочитать docroot, где конфиг лежит открытым, — и сам
// ключ тоже становится известен. Негадаемость тут не нужна: атакующий, знающий
// исходные данные, всё равно заведёт свой счёт, но испортить наш не сможет.
// Обменяли файл-метку с его гонкой двух процессов и постоянным риском «метка
// битая, счётчик молча не заводится навсегда» на вычисление без единого
// обращения к диску.
//
// Путей отказа нет: функция не пишет, не читает и не создаёт каталогов, то
// есть не может зафейлить. Поэтому здесь исчезают и fail-open, и запись в лог
// с reason=suffix, и проверка непустоты — вызывающий получает готовую строку
// всегда, а пустой суффикс как выходное значение больше невозможен.
function rate_state_suffix() {
    $seed = isset(AI_PROXY_CONFIG['external']['key'])
        ? (string)AI_PROXY_CONFIG['external']['key']
        : __FILE__;
    return substr(hash_hmac('sha256', 'garant-ai-rate-v1', $seed), 0, 16);
}

/**
 * Есть ли в теле апстрима результат, а не завёрнутая ошибка.
 *
 * Шлюз отдаёт провайдерскую ошибку кодом 200 с телом вида
 * {"error":{"code":502,"metadata":{"error_type":"provider_unavailable"}}} -
 * снаружи это выглядит как успех, но choices в теле нет. Успешное
 * завершение чата всегда несёт choices[0].message.content, поэтому его
 * отсутствие и есть признак отказа, как бы тело ни называлось.
 */
function upstream_carries_content($body) {
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        return false;
    }
    $content = isset($decoded['choices'][0]['message']['content'])
        ? $decoded['choices'][0]['message']['content']
        : null;
    return is_string($content) || is_array($content);
}

$path = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH);
if (!is_string($path)) {
    $path = '';
}

if ($path === '/ai/healthz') {
    // Спека говорит GET. На любой другой метод — общий 405, как и у движков.
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        log_reject('healthz', $path, 405, 'method_not_allowed');
        respond_json(405, array('error' => 'method_not_allowed'));
    }
    proxy_log_meta('engine', 'healthz');
    header('Content-Type: text/plain; charset=utf-8');
    echo "ok\n";
    exit;
}

// Отметка «локальный движок жив» от ПК владельца.
//
// Кто зовёт: задача автозапуска на его машине шлёт POST один раз при старте и
// дальше по таймеру. Что делает: обновляет время последнего подтверждения, по
// которому LOCAL_ALIVE_TTL решает, считать ли движок живым.
//
// Ответ всегда 200 с текущим остатком TTL, даже если запись не удалась:
// выключенный ПК ничего не спрашивает, и молчание об ошибке записи только
// заставит владельца гадать. Ошибка видна в error_log, а клиент приложения
// этот путь не зовёт вовсе.
if ($path === '/ai/local-alive') {
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        log_reject('local', $path, 405, 'method_not_allowed');
        respond_json(405, array('error' => 'method_not_allowed'));
    }
    $stored = local_mark_alive();
    if (!$stored) {
        proxy_log('local_alive_write_failed');
    }
    proxy_log_meta('engine', 'local');
    respond_json(200, array('alive' => true, 'ttl' => LOCAL_ALIVE_TTL));
}

/* ---------- ASR-сервер «Речевого сада» и датасет (GigaAM на ПК) ---------- */

// Пути, которые приложение «Речевой сад» зовёт через прокси. Они уходят
// на локальный ASR-сервер (FastAPI + GigaAM) по тому же туннелю, что и
// local-модель: {local.url}/asr/... -> cloudflared -> LiteLLM :8080
// (pass-through) -> FastAPI :8090. Пути /asr/* в LiteLLM выбраны
// намеренно: /v1/audio/transcriptions там уже занят встроенным
// OpenAI-совместимым маршрутом, pass-through его не перекрывает. Ключ local из ai-config.php наружу не
// отдаётся, клиентский Authorization не переносится. Пока ПК не отметился
// живым (local_alive), сразу 503: приложение откатывается на системный STT.
$asrRoutes = array(
    '/ai/v1/audio/transcriptions' => array(
        'upstream' => '/asr/transcribe',
        'methods' => array('POST'),
        'timeout' => 18,
        'json' => false,
    ),
    '/ai/v1/audio/health' => array(
        'upstream' => '/asr/health',
        'methods' => array('GET'),
        'timeout' => 6,
        'json' => false,
    ),
    '/ai/v1/sync' => array(
        'upstream' => '/asr/sync',
        'methods' => array('POST'),
        'timeout' => 12,
        'json' => true,
    ),
    '/ai/v1/dataset/clip' => array(
        'upstream' => '/asr/dataset/clip',
        'methods' => array('POST'),
        'timeout' => 20,
        'json' => false,
    ),
    '/ai/v1/dataset/delete' => array(
        'upstream' => '/asr/dataset/delete',
        'methods' => array('POST'),
        'timeout' => 10,
        'json' => true,
    ),
);
if (isset($asrRoutes[$path])) {
    $route = $asrRoutes[$path];
    $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '';
    if (!in_array($method, $route['methods'], true)) {
        header('Allow: ' . implode(', ', $route['methods']));
        log_reject('asr', $path, 405, 'method_not_allowed');
        respond_json(405, array('error' => 'method_not_allowed'));
    }
    if (!local_alive()) {
        log_reject('asr', $path, 503, 'engine_inactive');
        respond_json(503, array('error' => 'upstream_unavailable'));
    }
    $localCfg = engine_config('local');
    if ($localCfg === null) {
        log_reject('asr', $path, 503, 'config_invalid');
        respond_json(503, array('error' => 'upstream_unavailable'));
    }
    $rate_token = rate_state_suffix();
    $ip = client_ip();
    if (rate_limited($ip, $rate_token)) {
        header('Retry-After: 60');
        log_reject('asr', $path, 429, 'rate_limited');
        respond_json(429, array('error' => 'rate_limited'));
    }
    $raw = '';
    if ($method === 'POST') {
        $length = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
        if ($length > MAX_BODY_BYTES) {
            log_reject('asr', $path, 413, 'payload_too_large');
            respond_json(413, array('error' => 'payload_too_large'));
        }
        $in = @fopen('php://input', 'r');
        if ($in === false) {
            log_reject('asr', $path, 413, 'body_unreadable');
            respond_json(413, array('error' => 'payload_too_large'));
        }
        $raw = stream_get_contents($in, MAX_BODY_BYTES + 1);
        fclose($in);
        if ($raw === false || strlen($raw) > MAX_BODY_BYTES) {
            log_reject('asr', $path, 413, 'payload_too_large');
            respond_json(413, array('error' => 'payload_too_large'));
        }
    }
    // JSON-маршрутам нужен корректный device_id: без него запрос всё равно
    // бесполезен и не должен занимать туннель.
    if ($route['json']) {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)
            || !isset($decoded['device_id'])
            || !preg_match('/^[0-9a-fA-F]{8,64}$/', (string)$decoded['device_id'])) {
            log_reject('asr', $path, 400, 'bad_request');
            respond_json(400, array('error' => 'bad_request'));
        }
    }
    if (!function_exists('curl_init')) {
        log_reject('asr', $path, 503, 'curl_extension_missing');
        respond_json(503, array('error' => 'upstream_unavailable'));
    }
    $target = rtrim((string)$localCfg['url'], '/') . $route['upstream'];
    $headers = array(
        'Authorization: Bearer ' . $localCfg['key'],
        'User-Agent: garant-proxy/1.0',
        'Expect:',
    );
    if ($method === 'POST') {
        $contentType = isset($_SERVER['CONTENT_TYPE']) ? trim((string)$_SERVER['CONTENT_TYPE']) : '';
        if ($contentType !== '') {
            $headers[] = 'Content-Type: ' . $contentType;
        }
    }
    $ch = curl_init($target);
    $opts = array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => (int)$route['timeout'],
        CURLOPT_CONNECTTIMEOUT => CONNECT_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => $headers,
    );
    if ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $raw;
    }
    curl_setopt_array($ch, $opts);
    $started = microtime(true);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    $errno = curl_errno($ch);
    curl_close($ch);
    $ms = (int)round((microtime(true) - $started) * 1000);
    $bodySummary = ($status < 200 || $status >= 300) ? proxy_body_error_summary($body) : '';
    proxy_log_meta('upstream', 'asr');
    proxy_log_meta('engine', 'local');
    if ($bodySummary !== '') {
        // Разбираем сводку обратно в key=value, чтобы итоговая строка осталась
        // в том же формате, что и остальные поля.
        foreach (explode(' ', $bodySummary) as $part) {
            $eq = strpos($part, '=');
            if ($eq !== false) {
                proxy_log_meta(substr($part, 0, $eq), substr($part, $eq + 1));
            }
        }
    }
    if ($err !== '') {
        proxy_log_meta('err', $err);
    }
    if ($errno !== 0) {
        proxy_log_meta('errno', $errno);
    }
    proxy_log(sprintf(
        'upstream asr path=%s status=%d ms=%d bytes=%d ip=%s err=%s%s',
        $path,
        $status,
        $ms,
        ($body === false) ? 0 : strlen($body),
        substr(sha1($ip), 0, 12),
        $err === '' ? '-' : $err,
        $bodySummary === '' ? '' : ' ' . $bodySummary
    ));
    if ($body === false || $status === 0) {
        proxy_log_meta('error', 'upstream_unreachable');
        respond_json(503, array('error' => 'upstream_unreachable'));
    }
    // 401/403 (неверный ключ LiteLLM) наружу отдаём как 503: клиент поймёт
    // это как «сервер недоступен» и откатится на системный STT.
    if ($status === 401 || $status === 403) {
        proxy_log_meta('error', 'upstream_auth_failed');
        respond_json(503, array('error' => 'upstream_unavailable'));
    }
    if ($status < 200 || $status >= 300) {
        // Детали ошибок апстрима клиенту не отдаём (в них бывают пути и
        // имена моделей); коды 400/413/422/429 сохраняют смысл для отладки.
        $safeStatus = in_array($status, array(400, 413, 422, 429), true) ? $status : 502;
        proxy_log_meta('error', 'asr_error');
        respond_json($safeStatus, array('error' => 'asr_error'));
    }
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-AI-Engine: local');
    echo $body;
    exit;
}

$engines = array(
    '/ai/local/v1/chat/completions' => 'local',
    '/ai/v1/chat/completions' => 'chain',
);
if (!isset($engines[$path])) {
    // Engine неизвестен: пути до движка в коде ещё не было, а факт запроса
    // мимо обоих движков логировать надо — иначе 404 неотличим от тишины.
    log_reject('', $path, 404, 'not_found');
    respond_json(404, array('error' => 'not_found'));
}
$engine = $engines[$path];

// Недоступный движок отбивается до чтения тела: клиент уже прислал несколько
// сотен килобайт фотографии, и читать их впустую незачем. Без этого проверка
// ниже, в build_routes, дала бы тот же 503, но после stream_get_contents — то
// есть после лимита памяти и лимита скорости по IP. Лимит здесь тоже не
// тратим: один недоступный шаг не должен стоить места в окне минуты.
if (engine_inactive($engine)) {
    log_reject($engine, $path, 503, 'engine_inactive');
    respond_json(503, array('error' => 'upstream_unavailable'));
}

if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    log_reject($engine, $path, 405, 'method_not_allowed');
    respond_json(405, array('error' => 'method_not_allowed'));
}

// Суффикс каталога состояния счётчика. sys_get_temp_dir() общий, а имя
// '/garant-ai-rate' предсказуемо: чужой аккаунт на том же шаред-хостинге мог бы
// заранее создать каталог или подсунуть вместо него симлинк. Суффикс не даёт
// такого, и при этом переживает запросы — иначе счёт обнулялся бы на каждом.
// Чистая функция, путей отказа нет: проверки на непустоту здесь больше не
// нужны, каталог с пустым суффиксом не создаётся тем более.
$rate_token = rate_state_suffix();

$ip = client_ip();
if (rate_limited($ip, $rate_token)) {
    header('Retry-After: 60');
    log_reject($engine, $path, 429, 'rate_limited');
    respond_json(429, array('error' => 'rate_limited'));
}

// Проверяем Content-Length до чтения: post_max_size на хостинге 128M, а лимит
// памяти 512M, и PHP затащил бы в память произвольный мусор.
$length = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
if ($length > MAX_BODY_BYTES) {
    log_reject($engine, $path, 413, 'payload_too_large');
    respond_json(413, array('error' => 'payload_too_large'));
}
// Через fopen + stream_get_contents, а не file_get_contents с $context=null:
// на 8.1 null вместо ресурса даёт E_DEPRECATED на каждый запрос, а log_errors
// в файле включён принудительно — то есть в лог шёл бы мусор на каждый чих.
$in = @fopen('php://input', 'r');
if ($in === false) {
    log_reject($engine, $path, 413, 'body_unreadable');
    respond_json(413, array('error' => 'payload_too_large'));
}
// MAX_BODY_BYTES + 1, а не ровно лимит: лишний байт нужен, чтобы отличить
// тело ровно в лимит от тела длиннее лимита.
$raw = stream_get_contents($in, MAX_BODY_BYTES + 1);
fclose($in);
if ($raw === false || strlen($raw) > MAX_BODY_BYTES) {
    log_reject($engine, $path, 413, 'payload_too_large');
    respond_json(413, array('error' => 'payload_too_large'));
}

$incoming = json_decode($raw, true);
if (!is_array($incoming) || !isset($incoming['messages'])
    || !is_array($incoming['messages']) || count($incoming['messages']) === 0) {
    log_reject($engine, $path, 400, 'messages_required');
    respond_json(400, array('error' => 'messages_required'));
}

// Флаг задачи от клиента: 'text' — диалоговое приложение (например,
// интервьюер-биограф), всё прочее — отсутствующий флаг, 'image', мусор —
// прежнее поведение распознавания. По умолчанию image, чтобы существующие
// приложения, о флаге не знающие, продолжали работать как раньше. Флаг
// влияет на выбор моделей (provider_models) и на фазы текстовой цепочки
// (см. ниже). Наверх апстриму флаг не переносится — тело пересобирается
// из messages.
$task = (isset($incoming['task']) && $incoming['task'] === 'text') ? 'text' : 'image';

// Цепочка движков единого пути: прокси сам обходит движки по очереди.
// Отдельный путь local остаётся для дебага приложения.
//
// Порядок зависит от задачи. Распознаванию (image) нужен порядок
// local -> opencode -> openrouter: зрячие отобранные модели живут там,
// а openrouter в конце — как резерв ($models у него платный).
// Текстовой задаче (task=text) в едином пути отведён общий бюджет 60 с,
// разбитый на фазы: openrouter 25 с, повтор openrouter 25 с (если первая
// попытка не удалась), затем opencode 10 с. Повтор openrouter нужен, потому
// что :free-пул бывает занят или отвечает таймаутом: две попытки переживают
// одиночный сбой, не отдавая запрос в opencode с его десятью секундами.
// Флаг task на апстрим не переносится — он влияет только на выбор моделей
// и на разбиение бюджета.
$isTextChain = ($engine === 'chain' && (string)$task === 'text');
// Тело пересобирается: messages берём у клиента (там промпт и фото), а модель
// и лимиты — свои, по каждому маршруту. Клиент не может подсунуть дорогую
// модель или поднять max_tokens. Заголовок Authorization клиента не
// переносится: свой ставим ниже, по маршруту.
//
// max_tokens — потолок ОТВЕТА, не контекста: для реплик интервьюера хватает
// с запасом, а запас нужен будущей длинной генерации («литературный»
// пересказ главы — 12-15К токенов). Для коротких ответов моделей это просто
// потолок, не цель. Некоторые :free-апстримы отвергают чужой лимит 400-м —
// цепочка в этом случае перебирает модели дальше, как при любом отказе.
$outgoing = array(
    'messages' => $incoming['messages'],
    'temperature' => 0.1,
    'max_tokens' => 20000,
);

// Маршруты и фазы цепочки, по порядку. Недоступный движок маршрутов не
// строит: build_routes возвращает пусто, и цепочка идёт дальше, не тратя
// ни секунды на сеть.
//
// Фазы нужны текстовой задаче: каждая задаёт свой слайс общего бюджета,
// а маршруты openrouter строятся один раз и переиспользуются в фазе повтора.
// Пауза, поставленная неудачей первой попытки, действует на следующие
// запросы, но не должна выкидывать хост из ретрая в этой же обработке.
$routePhases = array();
$globalDeadline = null;
if ($isTextChain) {
    // Страховка от дефолтного max_execution_time=30 с на шаред-хостинге:
    // текстовая цепочка легально живёт до 60 с. Если хостинг запрещает
    // менять лимит, вызов тихо вернёт false.
    @set_time_limit((int)TEXT_TOTAL_TIMEOUT + 10);
    $globalDeadline = microtime(true) + (int)TEXT_TOTAL_TIMEOUT;
    $openrouterRoutes = build_routes('openrouter', $task, true);
    $opencodeRoutes = build_routes('opencode', $task, true);
    if (!empty($openrouterRoutes)) {
        $routePhases[] = array(
            'name' => 'openrouter',
            'routes' => $openrouterRoutes,
            'budget' => (int)TEXT_OPENROUTER_TIMEOUT,
        );
        $routePhases[] = array(
            'name' => 'openrouter_retry',
            'routes' => $openrouterRoutes,
            'budget' => (int)TEXT_OPENROUTER_TIMEOUT,
        );
    }
    if (!empty($opencodeRoutes)) {
        $routePhases[] = array(
            'name' => 'opencode',
            'routes' => $opencodeRoutes,
            'budget' => (int)TEXT_OPENCODE_TIMEOUT,
        );
    }
} else {
    $chainEngines = ($engine === 'chain')
        ? array('local', 'opencode', 'openrouter')
        : array($engine);
    $routes = array();
    foreach ($chainEngines as $subEngine) {
        foreach (build_routes($subEngine, $task) as $route) {
            $routes[] = $route;
        }
    }
    if (!empty($routes)) {
        $routePhases[] = array(
            'name' => 'chain',
            'routes' => $routes,
            'budget' => 0,
        );
    }
}

$routes = array();
$phaseIndex = 0;
foreach ($routePhases as $phase) {
    foreach ($phase['routes'] as $route) {
        $route['phase'] = (string)$phase['name'];
        $route['phase_index'] = $phaseIndex;
        $route['phase_budget'] = (int)$phase['budget'];
        $routes[] = $route;
    }
    $phaseIndex++;
}
if (empty($routes)) {
    log_reject($engine, $path, 503, 'no_routes task=' . $task);
    respond_json(503, array('error' => 'upstream_unavailable'));
}

$body = false;
$status = 0;
$ms = 0;
$tried = 0;
$lastStatus = 0;
$error = '';
// Метка канала, который ответил: 'primary' или 'fallback'. Отдаётся клиенту
// заголовком, а не телом, чтобы не раскрывать провайдера и модель.
$servedLabel = '';
// Движок, ответивший на запрос цепочки: local, opencode или openrouter.
// Отдаётся клиенту заголовком X-AI-Engine — приложение по нему различает
// движки в логах.
$servedEngine = '';
// Хосты, провалившиеся в текущей фазе. Для image-цепочки это запрет
// опрашивать остальные модели хоста в этом проходе; для текстовой —
// только отметка «хост уже наказан» (чтобы не дублировать provider_cooling).
// Сбрасывается на границе фаз, чтобы повтор openrouter снова попробовал
// тот же хост: первая неудача ставит его на паузу для следующих запросов,
// но не должна отменять ретрай внутри этого же.
$seenFailedHosts = array();
// Хосты, отвергшие ключ (401/403): их не повторяем ни в этой, ни в
// следующих фазах — ключ тот же, результат будет тот же.
$authFailedHosts = array();
$currentPhaseIndex = -1;
$phaseDeadline = null;
$phaseName = '';

foreach ($routes as $route) {
    if ((int)$route['phase_index'] !== $currentPhaseIndex) {
        $currentPhaseIndex = (int)$route['phase_index'];
        $phaseName = (string)$route['phase'];
        $seenFailedHosts = array();
        $phaseBudget = (int)$route['phase_budget'];
        $phaseDeadline = ($phaseBudget > 0) ? (microtime(true) + $phaseBudget) : null;
    }
    // Общий дедлайн текстовой цепочки: 25 + 25 + 10 = 60 с. Проверяем до
    // попытки: если бюджет исчерпан, дальше не идём и возвращаем 503.
    if ($globalDeadline !== null && deadline_seconds_left($globalDeadline) <= 0) {
        proxy_log(sprintf(
            'text_budget_exhausted phase=%s tried=%d/%d',
            $phaseName,
            $tried,
            count($routes)
        ));
        break;
    }
    // Слайс фазы кончился (например, первая модель openrouter съела все 25 с) —
    // следующие маршруты этой фазы пропускаем; следующая фаза получит свой
    // свежий слайс, если общий дедлайн ещё жив.
    if ($phaseDeadline !== null && deadline_seconds_left($phaseDeadline) <= 0) {
        continue;
    }
    if (isset($authFailedHosts[$route['host']])) {
        continue;
    }
    // Для текстовой цепочки падение одной модели не выключает остальные
    // модели того же хоста в этой фазе: суммарное время фазы всё равно
    // ограничено её слайсом 25 с, а следующая модель может быть доступна.
    // Для image-цепочки прежнее правило «один хост — одна попытка за проход»
    // сохранено.
    if (!$isTextChain && isset($seenFailedHosts[$route['host']])) {
        continue;
    }
    // Бюджет попытки: свой у маршрута, легаси-дележ — у цепочки без бюджета.
    // Для текстовой цепочки он дополнительно урезается остатком слайса фазы
    // и общим дедлайном 60 с. Первая модель фазы получает полный слайс:
    // если она ответит быстро, остаток достанется следующим моделям цепочки.
    $attemptNumber = $tried + 1;
    $attemptTimeout = (count($routes) === 1 && !isset($route['budget']))
        ? (int)engine_timeout($engine, $task)
        : (isset($route['budget'])
            ? (int)$route['budget']
            : route_timeout($attemptNumber, count($routes)));
    if ($phaseDeadline !== null) {
        $phaseLeft = deadline_seconds_left($phaseDeadline);
        if ($phaseLeft <= 0) {
            continue;
        }
        $attemptTimeout = min($attemptTimeout, $phaseLeft);
    }
    if ($globalDeadline !== null) {
        $globalLeft = deadline_seconds_left($globalDeadline);
        if ($globalLeft <= 0) {
            proxy_log(sprintf(
                'text_budget_exhausted phase=%s tried=%d/%d',
                $phaseName,
                $tried,
                count($routes)
            ));
            break;
        }
        $attemptTimeout = min($attemptTimeout, $globalLeft);
    }
    if ($attemptTimeout < 1) {
        continue;
    }
    $tried = $attemptNumber;
    $outgoing['model'] = $route['model'];
    // num_ctx едет с маршрутом, а не выводится из $engine: маршрутом на шаге
    // opencode может быть локальный провайдер. Ставим и убираем явно, иначе
    // лимит предыдущего маршрута утечёт в следующий — локальный контекст,
    // подставленный облачному, или наоборот.
    if (isset($route['num_ctx']) && $route['num_ctx'] !== null) {
        $outgoing['num_ctx'] = $route['num_ctx'];
        $outgoing['options'] = array('num_ctx' => $route['num_ctx']);
    } else {
        unset($outgoing['num_ctx'], $outgoing['options']);
    }
    $payload = json_encode($outgoing);
    if (!is_string($payload) || $payload === '') {
        log_reject($engine, $path, 400, 'payload_not_encodable');
        respond_json(400, array('error' => 'payload_not_encodable'));
    }

$headers = array(
    'Authorization: Bearer ' . $route['key'],
    'Content-Type: application/json',
    'User-Agent: garant-proxy/1.0',
);
    // x-opencode-session нужен только провайдерам семейства opencode: без него
    // OpenCode Go отвечает 400 MissingSessionID. OpenRouter такого заголовка не
    // требует, а лишний ему не вредит, но неразборчиво слать его всем подряд.
    if ($route['needs_session']) {
        $incoming_session = isset($_SERVER['HTTP_X_OPENCODE_SESSION'])
            ? $_SERVER['HTTP_X_OPENCODE_SESSION']
            : '';
        $headers[] = 'x-opencode-session: ' . opencode_session_id($incoming_session);
    }

    $ch = curl_init($route['url']);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        // Свой бюджет маршрута. Делёж route_timeout больше не применяется ни
        // к одному боевому движку: он резал opencode до 12 с при живых 20-26,
        // а с приписыванием локалки первым маршрутом стало бы ещё хуже. Легаси-
        // движок external с тремя маршрутами остаётся на старом дележаке.
        CURLOPT_TIMEOUT => $attemptTimeout,
        CURLOPT_CONNECTTIMEOUT => CONNECT_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => $headers,
    ));
    $started = microtime(true);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    // Код нужен, чтобы отличить «хост умирал долго» (таймаут всего бюджета)
    // от «хост мёртв» (отказ/DNS/таймаут соединения): текст curl_error зависит
    // от локали, а число стабильно.
    $errno = curl_errno($ch);
    curl_close($ch);
    $ms = (int)round((microtime(true) - $started) * 1000);
    $bodySummary = ($status === 200) ? '' : proxy_body_error_summary($body);
    proxy_log_unset(array('err', 'errno', 'err_code', 'err_type', 'err_msg', 'err_raw', 'detail', 'msg', 'error'));
    proxy_log_meta('engine', $engine);
    proxy_log_meta('task', $task);
    proxy_log_meta('result_engine', isset($route['engine']) ? (string)$route['engine'] : '');
    if ($error !== '') {
        proxy_log_meta('err', $error);
    }
    if ($errno !== 0) {
        proxy_log_meta('errno', $errno);
    }
    if ($bodySummary !== '') {
        foreach (explode(' ', $bodySummary) as $part) {
            $eq = strpos($part, '=');
            if ($eq !== false) {
                proxy_log_meta(substr($part, 0, $eq), substr($part, $eq + 1));
            }
        }
    }

    proxy_log(sprintf(
        'try=%d/%d engine=%s route_engine=%s task=%s phase=%s model=%s host=%s ip=%s status=%d ms=%d bytes=%d err=%s%s',
        $tried,
        count($routes),
        $engine,
        isset($route['engine']) ? (string)$route['engine'] : '-',
        $task,
        $phaseName,
        $route['model'],
        $route['host'],
        substr(sha1($ip), 0, 12),
        $status,
        $ms,
        ($body === false) ? 0 : strlen($body),
        $error === '' ? '-' : $error,
        $bodySummary === '' ? '' : ' ' . $bodySummary
    ));

    // Для текстовой цепочки seenFailedHosts внутри фазы — только отметка
    // «хост уже наказан» (не дублировать provider_cooling), а не запрет
    // опрашивать следующие модели этого хоста в той же фазе.
    $hostFailed = isset($seenFailedHosts[$route['host']]) ? $seenFailedHosts[$route['host']] : false;

    // Успех - и дальше не идём. 200 означает, что цепочка моделей этого
    // провайдера уже отдала лучшее, что могла. Паузу снимаем: провайдер жив.
    if ($body !== false && $status === 200 && upstream_carries_content($body)) {
        $servedLabel = $route['label'];
        $servedEngine = isset($route['engine']) ? (string)$route['engine'] : '';
        provider_mark_success($route['host']);
        break;
    }
    // Тот же 200, но тело без choices: шлюз завернул провайдерскую ошибку в
    // успешный код ответа - так делает OpenRouter, когда у бесплатной модели
    // не нашлось бэкенда. Это отказ маршрута, а не успех, и объявлять его
    // успехом нельзя: выйдя из цикла, мы отдали бы клиенту 502
    // upstream_malformed, не спросив следующую модель цепочки.
    //
    // Хост на паузу здесь не ставим намеренно: провайдер жив, не нашёлся
    // только один модельный бэкенд, и следующая модель того же хоста обязана
    // быть опрошена.
    if ($body !== false && $status === 200) {
        $envelopeSummary = proxy_body_error_summary($body);
        proxy_log(sprintf(
            'upstream_error_envelope engine=%s model=%s host=%s%s',
            isset($route['engine']) ? (string)$route['engine'] : '',
            $route['model'],
            $route['host'],
            $envelopeSummary === '' ? '' : ' ' . $envelopeSummary
        ));
        $lastStatus = 200;
        $body = false;
        $status = 0;
        continue;
    }
    $lastStatus = $status;
    // 401/403 - это не «модель недоступна», а неверный ключ: остальные
    // маршруты на том же ключе (тот же хост) провалятся так же, поэтому их
    // в этом проходе больше не опрашиваем. Цепочка при этом продолжается:
    // у других движков свои ключи, и им этот провал нипочём.
    if ($status === 401 || $status === 403) {
        $seenFailedHosts[$route['host']] = true;
        $authFailedHosts[$route['host']] = true;
        $body = false;
        $status = 0;
        continue;
    }
    // Недоступность хоста, а не конкретной модели: обрыв, 5xx,
    // пустой или нечитаемый ответ. Ставим провайдера на паузу, чтобы следующий
    // запрос ушёл к другому сразу, не повторяя оплаченный таймаут.
    //
    // Исключение — медленная локалка: движок принял соединение и жевал почти
    // весь свой бюджет, но не уложился. Хост при этом жив: мёртвый умер бы на
    // CONNECT_TIMEOUT или отказе сразу, не дотянув до конца бюджета. Чаще
    // всего это холодная модель, которая к следующему запросу уже прогрета, —
    // наказывать её паузой значит слать следующие запросы в медленный
    // opencode зря. Действует только на local: таймаут облака — признак
    // по-настоящему больного провайдера, там пауза остаётся.
    // 28 — CURLE_OPERATION_TIMEDOUT (PHP не объявляет CURLE_*-константы).
    // Порог «почти весь бюджет»: бюджет local 13с, смерть соединения — 8с,
    // запас 2с на гранулярность замера.
    $routeEngine = isset($route['engine']) ? (string)$route['engine'] : '';
    $slowLocalTimeout = ($routeEngine === 'local')
        && $errno === 28
        && $ms >= (int)engine_timeout('local') * 1000 - 2000;
    if ($slowLocalTimeout) {
        proxy_log(sprintf(
            'local_slow_no_cooldown host=%s ms=%d',
            $route['host'],
            $ms
        ));
    }
    if (!$hostFailed && !$slowLocalTimeout && !in_array($status, array(400, 404, 422), true)) {
        $seenFailedHosts[$route['host']] = true;
        provider_mark_failure($route['host']);
        proxy_log(sprintf(
            'provider_cooling host=%s status=%d ms=%d cooldown=%d',
            $route['host'],
            $status,
            $ms,
            PROVIDER_COOLDOWN
        ));
    }
    $body = false;
    $status = 0;
}

// curl_init без проверки — фатал на каждом запросе, если расширения нет, и в
// логе остаётся одна строка PHP без внятного «чего» не хватило. Проверка
// превращает белый экран в диагностируемое состояние: в лог причина, клиенту
// 503, то есть тот же код, что у недоступного апстрима.
if (!function_exists('curl_init')) {
    log_reject($engine, $path, 503, 'curl_extension_missing');
    respond_json(503, array('error' => 'upstream_unavailable'));
}

if ($body === false || $status === 0) {
    proxy_log_meta('error', 'upstream_unreachable');
    respond_json(503, array('error' => 'upstream_unreachable'));
}

// 401/403 апстрима не показываем как есть: приложение прочитало бы это как
// «неверный ключ» про наш сервер, хотя со стороны пользователя всё верно.
// 503 переводится в «занято» и уводит цепочку на второй движок.
if ($status === 401 || $status === 403) {
    proxy_log_meta('error', 'upstream_auth_failed');
    $status = 503;
}

// Дословно тело апстрима наружу не отдаётся никогда. На не-200 уходит свой
// JSON: в тексте ошибки провайдер печатает движок, модель и маскированный ключ
// («Incorrect API key provided: sk-…***…»), то есть утечку ключа в ослабленной
// форме плюс перебор по символам. На 200 тело тоже пересобирается: дословный
// ответ несёт model и system_fingerprint провайдера, то есть прямо говорит
// пользователю, какой движок сработал. Приложение из ответа читает только
// choices[0].message.content, поэтому наружу уходит ровно это и ничего больше.
// Лог выше ответа не касается: в нём остаются только статус, длительность и
// strlen($body), взятый до подмены.
http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
// Метка канала, ответившего на 200. Приложение по ней различает основной и
// резервный провайдер и помечает результат. Значение - строго из
// ('primary','fallback'), то есть произвольная строка сюда не попадает.
if ($status === 200 && $servedLabel !== '') {
    header('X-AI-Channel: ' . $servedLabel);
}
// Движок, ответивший на запрос цепочки. Строго из закрытого списка, иначе
// заголовок не ставится вовсе: произвольная строка из конфига в ответ
// попасть не должна.
if (
    $status === 200 &&
    in_array($servedEngine, array('local', 'opencode', 'openrouter'), true)
) {
    header('X-AI-Engine: ' . $servedEngine);
}
if ($status === 200) {
    // Пустое тело при 200 — клиент тихо получил бы 'empty' с ретраем и
    // разжёг бы фолбэк по кругу. Это ошибка апстрима, а не клиента: 502.
    if (trim($body) === '') {
        proxy_log_meta('error', 'upstream_empty');
        respond_json(502, array('error' => 'upstream_empty'));
    }
    $decoded = json_decode($body, true);
    $content = null;
    if (is_array($decoded) && isset($decoded['choices'][0]['message']['content'])) {
        // content бывает строкой (text-only движок) и списком частей
        // (мультимодальные). Приложение умеет и то, и то, поэтому значение
        // переносим как есть; всё остальное — отбрасываем.
        $content = $decoded['choices'][0]['message']['content'];
    }
    // Разбор не удался или content нет — подменять тело своим нельзя: клиент
    // получил бы правдоподобный JSON без результата. 502 честнее.
    if (!is_string($content) && !is_array($content)) {
        proxy_log_meta('error', 'upstream_malformed');
        respond_json(502, array('error' => 'upstream_malformed'));
    }
    $minimal = json_encode(
        array('choices' => array(array('message' => array('content' => $content)))),
        JSON_UNESCAPED_UNICODE
    );
    if (!is_string($minimal) || $minimal === '') {
        proxy_log_meta('error', 'upstream_malformed');
        respond_json(502, array('error' => 'upstream_malformed'));
    }
    proxy_log_meta('result_engine', $servedEngine);
    proxy_log_meta('channel', $servedLabel);
    echo $minimal;
} else {
    proxy_log_meta('error', 'upstream_unavailable');
    echo json_encode(array('error' => 'upstream_unavailable'));
}
exit;

