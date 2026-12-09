<?php
namespace Awz\Allxls\Helper;

/**
 * Быстрый потоковый читатель XML/YML (XMLReader, побайтово, файл не грузится в память).
 *
 * «Лист» — это повторяющийся элемент XML по заданному пути произвольной глубины,
 * например items->item, categories->section, shop->offers->offer.
 * Пути передаются в конструктор списком строк ('items->item', 'shop->offers->offer').
 *
 * Строка листа = плоская карта колонок:
 *  - тег элемента        -> ключ = имя тега (category, name)
 *  - атрибут тега        -> ключ = tag_attrимя, имя атрибута сохраняется как в XML
 *                           (<category id="111474" parentId="30149"> -> category_id, category_parentId)
 *  - вложенные теги      -> ключ = родитель_тег (image_url)
 *  - именованный тег     -> элемент с атрибутом name: текст -> тег_транслит(name)
 *                           (<warehouse name="Самара" unit="шт">5</warehouse> ->
 *                            warehouse_samara, warehouse_samara_unit + ключ warehouse + warehouse_json)
 *  - warehouse_json      -> агрегат всех именованных элементов тега в JSON:
 *                           [{"name":"Самара","unit":"шт","value":5},...]
 *  - повторяющиеся теги  -> значения склеиваются через разделитель (по умолчанию ", ")
 *
 * Два режима работы:
 *  1) readSheetsHead($maxItems) — разовое чтение шапки (union ключей) и сэмплов всех листов.
 *  2) Пошаговый режим с сохранением состояния: openSheet() -> readNextRow() ->
 *     getState()/setState(). Состояние — индекс листа, число прочитанных элементов
 *     и байтовая позиция курсора (см. ниже).
 *
 * Байтовый курсор (как у CSV): после каждого прочитанного элемента листа
 * запоминается байтовая позиция файла сразу после его закрывающего тега
 * (например после '</offer>'), она хранится в состоянии ('bytePos') и между
 * хитами reader открывается прямо на этой позиции через stream-wrapper
 * 'awzseek' — промотка с начала файла не выполняется. Позиция ищется
 * лексером по закрывающему тегу элемента листа (с учетом вложенности и
 * родителей пути). Корректно для однобайтовых кодировок (UTF-8, CP1251,
 * KOI8-R — тег ASCII-прозрачен); для UTF-16/UTF-32 — промотка seek-ом
 * от начала файла.
 */
class FastXmlReader {

	/** @var string абсолютный путь к файлу */
	private string $absPath;

	/** @var array[] список листов: [['NAME'=>..,'PATH'=>..,'SEGMENTS'=>[]],...] */
	private array $sheets = [];

	/** @var array состояние пошагового чтения */
	private array $state = [
		'sheetIndex' => -1, // индекс текущего листа
		'lastRow'    => 0,  // число полностью прочитанных элементов текущего листа
		'bytePos'    => 0,  // байтовая позиция курсора: после закрывающего тега последнего обработанного элемента (0 — с начала файла)
		'done'       => false,
	];

	/** @var \XMLReader|null открытый reader текущего листа */
	private $reader = null;

	/** @var array порядок ключей колонок для выравнивания строк (пусто — union первых N элементов) */
	private array $keys = [];

	/** @var int[] кеш итоговых количеств элементов по листам */
	private array $totalRowsCache = [];

	/** @var string разделитель повторяющихся значений */
	private string $repeatDelim = ', ';

	/** @var int максимум динамических ключей именованных элементов одного тега в строке (значения сверх лимита идут только в общие ключи и JSON-агрегат) */
	private int $maxRepeats = 10;

	/** @var string имя служебного атрибута-названия (его значение формирует именованные ключи тег_<имя>); настраивается (SETNAME_ATTR, по умолчанию name) */
	private string $nameAttr = 'name';

	/** @var array пользовательские динамические колонки (HEADER => true) — всегда формируются, лимит maxRepeats на них не действует */
	private array $forcedKeys = [];

	/** @var array счетчик именованных ключей по тегам при чтении шапки (лимит maxRepeats действует на весь union шапки, а не на каждый элемент) */
	private array $headNamedCount = [];

	/** @var array наблюдаемые атрибуты по тегам (тег => [имя атрибута,...]); заполняется при чтении шапки (collectNames) — для подсказок динамических колонок в UI */
	private array $tagAttrs = [];

	/** @var array наблюдаемые названия именованных элементов по тегам (тег => [транслит => ['NAME'=>исходное,'ATTRS'=>[атрибуты]]]); заполняется при чтении шапки — для подсказок динамических колонок в UI */
	private array $tagNames = [];

	/** @var string[] стек открытых тегов текущего потока (для матчинга пути) */
	private array $elemStack = [];

	/** @var bool отслеживать байтовый курсор (однобайтовая кодировка, запись позиции после каждого элемента) */
	private bool $trackByte = false;

	/** @var resource|null raw-хэндл файла для поиска закрывающего тега элемента (байтовый курсор) */
	private $rawFh = null;
	/** @var resource|null файловый хэндл пошагового скана итогов (scanTotalsStep) */
	private $scanFh = null;
	/** @var string буфер пошагового скана итогов */
	private string $scanBuf = '';
	/** @var int байтовое смещение $this->scanBuf[0] в файле */
	private int $scanBufStart = 0;
	/** @var int текущая позиция скана внутри scanBuf */
	private int $scanBufPos = 0;

	/** @var string персистентный буфер лексера scanItemEnd (не читается заново на каждую строку) */
	private string $rawBuf = '';

	/** @var int байтовое смещение $this->rawBuf[0] в файле */
	private int $rawBufStart = 0;

	/** @var int текущая позиция скана внутри rawBuf */
	private int $rawBufPos = 0;

	/** @var string|null кеш определения многобайтовой кодировки ('' — не mb, иначе UTF-16LE/BE, UTF-32LE/BE) */
	private ?string $mbEncCache = null;

	/** @var resource|null хэндл сканера гигантских элементов для многобайтовых кодировок */
	private $mbFh = null;
	/** @var string буфер сканера многобайтовых файлов */
	private string $mbBuf = '';
	/** @var int байтовое смещение $this->mbBuf[0] в файле */
	private int $mbBufStart = 0;
	/** @var int текущая позиция скана внутри mbBuf */
	private int $mbBufPos = 0;
	/** @var bool сканер многобайтовых файлов дал сбой (битая позиция) — больше не пытаемся */
	private bool $mbScanFailed = false;

	/** @var bool читатель достиг конца потока (read()/next() вернули false):
	 * nodeType после EOF остается stale-ELEMENT — без флага seekNextItem
	 * зациклится на том же теге, а collectElement уйдет в рекурсию */
	private bool $readerEof = false;

	/** @var array карта именованных ключей колонок: ключ (tag_translitname) => исходное значение атрибута name */
	private array $namesMap = [];

	/** @var bool собирать namesMap (только чтение шапки/сэмплов). При импорте
	 * карта не нужна, а на файлах с тысячами уникальных именованных элементов
	 * (<param name="...">) ее накопление исчерпывает память за один хит */
	private bool $collectNames = false;

	/** @var int максимум байт одного значения строки (текст узла/атрибут).
	 * Огромные текстовые узлы (мегабайты в одном <offer>) при сборке строки
	 * размножаются копиями (значение + json_encode для хеша) и исчерпывают
	 * память; сверх лимита значение обрезается */
	public const VALUE_MAX_BYTES = 2097152;

	/** @var int максимум байт элемента листа (по лексеру): элемент большего
	 * размера пропускается целиком — один гигантский текстовый узел внутри
	 * материализуется $reader->value целиком и уносит процесс по памяти */
	public const ITEM_MAX_BYTES = 16777216;

	/** @var int максимум буфера скана конца элемента (лексер scanItemEnd):
	 * элемент большего размера не может быть валидным листом — скан
	 * прерывается до того, как уйдет до конца файла и умрет по таймауту */
	public const SCAN_BUF_MAX = 33554432;

	/** @var bool расширенная трассировка ридера (env AWZ_ALLXLS_FASTXML_DEBUG=1) */
	protected bool $dbgEnabled;

	/** @var float таймер текущей строки readNextRow */
	protected float $dbgRowT0 = 0.0;

	/** @var int счетчик readNextRow за процесс (для корреляции записей лога) */
	protected int $dbgRowSeq = 0;

	/** @var array накопленные тайминги фаз readNextRow (мс) за процесс */
	protected array $dbgTimers = [];

	/**
	 * Срез байтов файла для диагностики (очистка управляющих символов).
	 */
	protected function dbgSample(int $offset, int $len = 512): string
	{
		$fh = @fopen($this->absPath, 'rb');
		if (!$fh) {
			return '';
		}
		fseek($fh, max(0, $offset));
		$raw = (string)fread($fh, $len);
		fclose($fh);
		return (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '?', $raw);
	}

	public function __construct(string $absPath, array $paths = [])
	{
		$this->absPath = $absPath;
		$this->dbgEnabled = (string)getenv('AWZ_ALLXLS_FASTXML_DEBUG') === '1';
		foreach ($paths as $path) {
			$segments = self::parsePath((string)$path);
			if (count($segments) < 2) {
				// путь должен содержать минимум родителя и элемент (items->item)
				continue;
			}
			$this->sheets[] = [
				'NAME'     => implode('->', $segments),
				'PATH'     => implode('->', $segments),
				'SEGMENTS' => $segments,
			];
		}
	}

	public function __destruct()
	{
		$this->close();
	}

	/**
	 * Отладочная запись в PSR-лог (только при AWZ_ALLXLS_FASTXML_DEBUG=1).
	 */
	protected function dbg(string $msg, array $ctx = []): void
	{
		if (!$this->dbgEnabled) {
			return;
		}
		\Awz\Allxls\Logger::debug('FastXmlReader[dbg]: ' . $msg, $ctx);
	}

	/**
	 * Замер фазы трассировки: накапливает мс по ключу (для сводки строки).
	 */
	protected function dbgPhase(string $key, float $from): void
	{
		if (!$this->dbgEnabled) {
			return;
		}
		$ms = (microtime(true) - $from) * 1000;
		$this->dbgTimers[$key] = ($this->dbgTimers[$key] ?? 0) + $ms;
		return;
	}

	/** Включена ли расширенная трассировка. */
	public function isDebugEnabled(): bool
	{
		return $this->dbgEnabled;
	}

	/** Накопленные тайминги фаз (мс) за процесс. */
	public function getDebugTimers(): array
	{
		return $this->dbgTimers;
	}

	/**
	 * Разбор строки пути в сегменты ('items->item' / 'shop/offers/offer' / 'items>item')
	 * @return string[]
	 */
	public static function parsePath(string $path): array
	{
		$path = str_replace(['->', '>'], '/', (string)$path);
		$segments = [];
		foreach (explode('/', $path) as $seg) {
			$seg = trim($seg);
			if ($seg === '') continue;
			$segments[] = mb_strtolower($seg);
		}
		return $segments;
	}

	/**
	 * Список листов (путей): [['NAME','PATH','SEGMENTS'],...]
	 */
	public function getSheets(): array
	{
		return $this->sheets;
	}

	/**
	 * Индекс листа по имени (полный путь листа)
	 */
	public function getSheetIndexByName(string $name): int
	{
		foreach ($this->sheets as $idx => $sheet) {
			if ((string)$sheet['NAME'] === $name) {
				return (int)$idx;
			}
		}
		return -1;
	}

	/**
	 * Итоговое количество элементов листа.
	 * Определяется полным сканом файла (кеш на процесс).
	 */
	public function getTotalRows(int $sheetIndex): int
	{
		if (isset($this->totalRowsCache[$sheetIndex])) {
			return $this->totalRowsCache[$sheetIndex];
		}
		if (!isset($this->sheets[$sheetIndex])) {
			return 0;
		}
		$count = 0;
		// openStream() сбрасывает elemStack и readerEof (общие для инстанса) —
		// сохраняем состояние основного потока: getTotalRows вызывается
		// посреди чтения листа, затертый стек ломает матчинг пути в
		// seekNextItem, а stale readerEof=true после полного скана
		// завершал чтение после первого элемента
		$stackBak = $this->elemStack;
		$eofBak = $this->readerEof;
		$trackBak = $this->trackByte;
		$reader = $this->openStream($this->sheets[$sheetIndex]['SEGMENTS']);
		if ($reader) {
			$segments = $this->sheets[$sheetIndex]['SEGMENTS'];
			while ($this->seekNextItem($reader, $segments)) {
				$count++;
				// потребляем тело найденного элемента, иначе seek снова
				// сработает на том же теге (reader не сдвинулся)
				$this->skipItemBody($reader);
			}
			$reader->close();
		}
		$this->elemStack = $stackBak;
		$this->readerEof = $eofBak;
		$this->trackByte = $trackBak;
		$this->totalRowsCache[$sheetIndex] = $count;
		return $count;
	}

	/**
	 * Пошаговый скан итогового количества строк листа (лимитированный по времени):
	 * продолжается с байтовой позиции и стека тегов прошлого вызова — большой файл
	 * сканируется за несколько вызовов без выхода за лимит времени хита.
	 *
	 * Сопоставление элемента листа — суффикс-матчинг стека (как в seekNextItem/
	 * scanItemEnd), CDATA/комментарии/PI пропускаются. При достижении дедлайна
	 * посреди элемента листа позиция откатывается к началу его стартового тега
	 * (элемент будет пересчитан при следующем вызове — count не завышается).
	 *
	 * @param int $sheetIndex индекс листа
	 * @param int $fromByte байтовая позиция продолжения скана
	 * @param array $stackState стек открытых тегов прошлого вызова (имена, localName)
	 * @param int $count накопленное количество элементов листа
	 * @param float $deadline microtime(true), после которого скан останавливается
	 * @return array {pos: int, stack: array, count: int, done: bool}
	 */
	public function scanTotalsStep(int $sheetIndex, int $fromByte, array $stackState, int $count, float $deadline): array
	{
		$result = ['pos' => $fromByte, 'stack' => array_values($stackState), 'count' => $count, 'done' => false];
		if (!isset($this->sheets[$sheetIndex]) || !is_file($this->absPath)) {
			$result['done'] = true;
			return $result;
		}
		if ($this->scanFh === null) {
			$this->scanFh = @fopen($this->absPath, 'rb');
			if (!$this->scanFh) {
				$result['done'] = true;
				return $result;
			}
		}
		if ($fromByte !== $this->scanBufStart + $this->scanBufPos) {
			$this->scanBuf = '';
			$this->scanBufStart = max(0, $fromByte);
			$this->scanBufPos = 0;
		}
		$size = (int)@filesize($this->absPath);
		if ($this->scanBufStart >= $size) {
			$result['done'] = true;
			return $result;
		}
		$segments = $this->sheets[$sheetIndex]['SEGMENTS'];
		$leaf = strtolower((string)end($segments));
		$need = count($segments) - 1;
		$parents = array_slice($segments, 0, $need);
		$stack = array_values($stackState);
		$openCnt = 0;
		$ckpt = null; // {pos, stack, count} — откат при дедлайне посреди элемента
		$needMore = false;
		// возобновляемый скан незавершенного тега/CDATA между чанками
		// (координаты — в системе текущего буфера)
		$tagScanFrom = -1;
		$tagQuote = '';
		$cdataScanFrom = -1;
		while (true) {
			if ($this->scanBufPos > 0) {
				$this->scanBuf = substr($this->scanBuf, $this->scanBufPos);
				$this->scanBufStart += $this->scanBufPos;
				$this->scanBufPos = 0;
			}
			if ($this->scanBuf === '' || $needMore) {
				if (microtime(true) >= $deadline) {
					return $ckpt !== null ? $ckpt : $result;
				}
				if (ftell($this->scanFh) !== $this->scanBufStart) {
					fseek($this->scanFh, $this->scanBufStart);
				}
				$chunk = fread($this->scanFh, 65536);
				if ($chunk === false || $chunk === '') {
					$result['pos'] = $size;
					$result['stack'] = [];
					$result['count'] = $count;
					$result['done'] = true;
					return $result;
				}
				$this->scanBuf .= $chunk;
				$needMore = false;
			}
			$buf = (string)substr($this->scanBuf, $this->scanBufPos);
			$bufStart = $this->scanBufStart + $this->scanBufPos;
			$bufLen = strlen($buf);
			$i = 0;
			while ($i < $bufLen) {
				if (microtime(true) >= $deadline) {
					return $ckpt !== null ? $ckpt : [
						'pos' => $bufStart + $i, 'stack' => $stack, 'count' => $count, 'done' => false,
					];
				}
				$lt = strpos($buf, '<', $i);
				if ($lt === false) {
					$i = $bufLen;
					break;
				}
				// скан конца тега возобновляемый (позиция/кавычка между чанками)
				if ($tagScanFrom < $lt) {
					$tagScanFrom = $lt;
					$tagQuote = '';
				}
				$tagEnd = $this->findTagEnd($buf, $lt, $bufLen, $tagScanFrom, $tagQuote);
				if ($tagEnd === -1) {
					$i = $lt;
					$tagScanFrom -= $lt;
					$needMore = true;
					break;
				}
				$tagScanFrom = -1;
				$tagQuote = '';
				$first = $buf[$lt + 1];
				if ($first === '!' || $first === '?') {
					if (substr($buf, $lt, 9) === '<![CDATA[') {
						$end = strpos($buf, ']]>', max($lt + 9, $cdataScanFrom));
						if ($end === false) {
							$i = $lt;
							$cdataScanFrom = max($cdataScanFrom - $lt, $lt + 9) - $lt;
							$needMore = true;
							break;
						}
						$cdataScanFrom = -1;
						$i = $end + 3;
						continue;
					}
					$i = $tagEnd + 1;
					continue;
				}
				if ($first === '/') {
					$name = $this->tagToken(substr($buf, $lt, $tagEnd - $lt + 1));
					if ($name !== '') {
						for ($k = count($stack) - 1; $k >= 0; $k--) {
							if ($stack[$k] === $name) {
								$stack = array_slice($stack, 0, $k);
								break;
							}
						}
						if ($openCnt > 0 && count($stack) < $openCnt) {
							$count++;
							$openCnt = 0;
							$ckpt = null;
						}
					}
					$i = $tagEnd + 1;
					continue;
				}
				$name = $this->tagToken(substr($buf, $lt, $tagEnd - $lt + 1));
				$isSelfClose = $tagEnd > 0 && $buf[$tagEnd - 1] === '/';
				$cnt = count($stack);
				if ($name !== '' && $name === $leaf
					&& $cnt >= $need
					&& ($need === 0 || !array_diff_assoc($parents, array_slice($stack, -$need)))
				) {
					if ($isSelfClose) {
						$count++;
						$i = $tagEnd + 1;
						continue;
					}
					// чекпоинт ДО входа в элемент листа: при дедлайне посреди
					// элемента продолжим с этого же тега (элемент пересчитается)
					$ckpt = [
						'pos' => $bufStart + $lt,
						'stack' => $stack,
						'count' => $count,
						'done' => false,
					];
					$openCnt = $cnt + 1;
				}
				if (!$isSelfClose) {
					$stack[] = $name;
				}
				$i = $tagEnd + 1;
			}
			$this->scanBufPos += $i;
		}
	}

	/**
	 * Порядок ключей колонок для выравнивания строк (устанавливается перед openSheet)
	 */
	public function setKeys(array $keys): void
	{
		$this->keys = array_map('strval', $keys);
	}

	/**
	 * Максимум динамических ключей именованных элементов одного тега в строке
	 * (<param name="..."> -> param_<имя>: первые N элементов формируют
	 * индивидуальные ключи, остальные — только общие ключи тега и JSON-агрегат).
	 * 0 — значение по умолчанию (10).
	 */
	public function setMaxRepeats(int $max): void
	{
		$this->maxRepeats = $max > 0 ? $max : 10;
	}

	/**
	 * Имя служебного атрибута-названия: его значение формирует именованные
	 * ключи (тег_транслитзначение). По умолчанию name; пусто — name.
	 */
	public function setNameAttr(string $name): void
	{
		$name = trim($name);
		$this->nameAttr = $name !== '' ? $name : 'name';
	}

	/**
	 * Пользовательские динамические колонки (HEADER) — их ключи формируются
	 * всегда, автоматический лимит maxRepeats на них не распространяется.
	 */
	public function setForcedKeys(array $headers): void
	{
		$this->forcedKeys = [];
		foreach ($headers as $h) {
			$h = trim((string)$h);
			if ($h !== '') $this->forcedKeys[$h] = true;
		}
	}

	/**
	 * Состояние пошагового чтения
	 */
	public function getState(): array
	{
		return $this->state;
	}

	public function setState(array $state): void
	{
		if (isset($state['sheetIndex'])) $this->state['sheetIndex'] = (int)$state['sheetIndex'];
		if (isset($state['lastRow'])) $this->state['lastRow'] = max(0, (int)$state['lastRow']);
		if (isset($state['bytePos'])) $this->state['bytePos'] = max(0, (int)$state['bytePos']);
		if (isset($state['done'])) $this->state['done'] = (bool)$state['done'];
	}

	public function close(): void
	{
		if ($this->reader) {
			try { $this->reader->close(); } catch (\Throwable $e) { /* ignore */ }
			$this->reader = null;
		}
		if ($this->rawFh !== null) {
			fclose($this->rawFh);
			$this->rawFh = null;
		}
		if ($this->scanFh !== null) {
			fclose($this->scanFh);
			$this->scanFh = null;
		}
		if ($this->mbFh !== null) {
			fclose($this->mbFh);
			$this->mbFh = null;
		}
		$this->mbBuf = '';
		$this->mbBufStart = 0;
		$this->mbBufPos = 0;
		$this->rawBuf = '';
		$this->rawBufStart = 0;
		$this->rawBufPos = 0;
		$this->scanBuf = '';
		$this->scanBufStart = 0;
		$this->scanBufPos = 0;
		if ($this->dbgEnabled && $this->dbgTimers) {
			$__sum = [];
			foreach ($this->dbgTimers as $__k => $__v) {
				$__sum[$__k.'_ms'] = round($__v, 2);
			}
			\Awz\Allxls\Logger::debug('FastXmlReader[dbg]: итоговые тайминги readNextRow (мс)', $__sum);
		}
	}

	/**
	 * Открытие листа с сохраненной позиции.
	 * После успешного вызова reader готов отдавать элементы начиная с state['lastRow']+1.
	 *
	 * Байтовый курсор (однобайтовые кодировки): если в состоянии есть позиция
	 * (bytePos > 0) —
	 * reader открывается сразу на ней через 'awzseek' (после закрывающего тега
	 * последнего обработанного элемента), промотка с начала файла не нужна.
	 * Иначе — промотка seek-ом от начала до элемента с номером lastRow+1.
	 *
	 * @param int $sheetIndex индекс листа (порядок в getSheets())
	 * @return bool
	 */
	public function openSheet(int $sheetIndex): bool
	{
		$this->close();
		if (!isset($this->sheets[$sheetIndex])) {
			return false;
		}
		// порядок ключей не задан явно — берем union шапки (первые 30 элементов)
		if (!$this->keys) {
			$this->keys = $this->sheetHeaderKeys($sheetIndex);
		}
		$segments = $this->sheets[$sheetIndex]['SEGMENTS'];
		// смена листа — байтовая позиция предыдущего листа не действует
		if ($this->state['sheetIndex'] !== $sheetIndex) {
			$this->state['bytePos'] = 0;
		}
		$bytePos = (int)($this->state['bytePos'] ?? 0);
		if ($bytePos > 0 && $this->isByteScanFile()) {
			// валидность позиции: курсор хранится сразу после '>' закрывающего тега
			$valid = false;
			$size = (int)@filesize($this->absPath);
			if ($bytePos < $size) {
				$fh = @fopen($this->absPath, 'rb');
				if ($fh) {
					fseek($fh, $bytePos - 1);
					$valid = fread($fh, 1) === '>';
					fclose($fh);
				}
			}
			if ($valid) {
				$reader = $this->openStreamAt($bytePos, $segments);
				if ($reader) {
					// первый read() инициализирует парсер (виртуальный корень
					// awzseek-потока); дальше элементы листа отдает seekNextItem
					if ($reader->read()) {
						$this->reader = $reader;
						$this->state['sheetIndex'] = $sheetIndex;
						$this->trackByte = true;
						\Awz\Allxls\Logger::debug(
							'FastXmlReader: чтение продолжено с байтовой позиции',
							['path' => $this->sheets[$sheetIndex]['PATH'], 'byte_pos' => $bytePos, 'last_row' => $this->state['lastRow']]
						);
						return true;
					}
					$reader->close();
				}
			}
			// позиция не открылась (за пределами файла/не на границе тега) —
			// фолбэк на промотку seek-ом
			\Awz\Allxls\Logger::warning(
				'FastXmlReader: байтовая позиция курсора недействительна — промотка с начала файла (O(lastRow), замедляет хит)',
				['path' => $this->sheets[$sheetIndex]['PATH'], 'byte_pos' => $bytePos, 'file_size' => $size, 'last_row' => $this->state['lastRow']]
			);
			$this->state['bytePos'] = 0;
		}
		$this->trackByte = $this->isByteScanFile();
		if (!$this->trackByte) {
			\Awz\Allxls\Logger::info(
				'FastXmlReader: многобайтовая кодировка — байтовый курсор недоступен, промотка с начала файла на каждом открытии листа',
				['path' => $this->sheets[$sheetIndex]['PATH'], 'last_row' => $this->state['lastRow']]
			);
		}
		$reader = $this->openStream($segments);
		if (!$reader) {
			return false;
		}
		// промотка к элементу с номером lastRow+1 с синхронизацией
		// байтового курсора: без нее bytePos оставался 0, а scanItemEnd
		// следующих строк сканировал файл с начала — курсор коммитился
		// на позицию другого элемента, возобновление шло мимо строки
		// (дедуп не узнавал строки — элементы дублировались)
		$scanPos = 0;
		for ($i = 0; $i < $this->state['lastRow']; $i++) {
			if (!$this->seekNextItem($reader, $segments)) {
				// сохраненная позиция за пределами файла — чтение завершено
				$reader->close();
				$this->state['done'] = true;
				return false;
			}
			$this->skipItemBody($reader);
			$end = $this->scanItemEnd($scanPos, $segments);
			if ($end < 0) {
				// скан не смог определить конец пропущенного элемента —
				// байтовый курсор недостоверен (следующий хит снова промотает)
				$scanPos = -1;
				break;
			}
			$scanPos = $end;
		}
		if ($scanPos > 0) {
			$this->state['bytePos'] = $scanPos;
		}
		$this->reader = $reader;
		$this->state['sheetIndex'] = $sheetIndex;
		return true;
	}

	/**
	 * Чтение следующего элемента текущего листа.
	 *
	 * @return array ['row' => номер (1-based), 'data' => array|null] — data=null, элементов больше нет
	 */
	public function readNextRow(): array
	{
		if ($this->state['done'] || $this->reader === null || !isset($this->sheets[$this->state['sheetIndex']])) {
			return ['row' => $this->state['lastRow'] + 1, 'data' => null];
		}
		$this->dbgRowSeq++;
		$this->dbgRowT0 = microtime(true);
		$__seq = $this->dbgRowSeq;
		$__rowNo = $this->state['lastRow'] + 1;
		$__bytePos0 = (int)$this->state['bytePos'];
		$this->dbg('row:start', ['seq' => $__seq, 'row' => $__rowNo, 'byte_pos' => $__bytePos0]);
		$segments = $this->sheets[$this->state['sheetIndex']]['SEGMENTS'];
		$__t = microtime(true);
		$seekOk = $this->seekNextItem($this->reader, $segments);
		$this->dbgPhase('seek', $__t);
		if (!$seekOk) {
			$this->dbg('row:seek_done_eof', ['seq' => $__seq, 'row' => $__rowNo, 'ms' => round((microtime(true) - $__t) * 1000, 2)]);
			$this->state['done'] = true;
			$this->close();
			return ['row' => $this->state['lastRow'] + 1, 'data' => null];
		}
		// защита по памяти: гигантский элемент (десятки МБ текста в одном узле)
		// материализуется $reader->value одной аллокацией и убивает процесс
		// по memory_limit молча (fatal без warning). Размер элемента оцениваем
		// байтовым лексером до чтения: превышение — тело пропускается,
		// значения строки собираются только из атрибутов
		$__itemEnd = -1;
		$__itemSkip = false;
		if ($this->trackByte) {
			$__t = microtime(true);
			$__itemEnd = $this->scanItemEnd($this->state['bytePos'], $segments);
			$this->dbgPhase('scan', $__t);
			if ($__itemEnd < 0) {
				\Awz\Allxls\Logger::warning(
					'FastXmlReader: scanItemEnd не смог определить конец элемента листа — лимит размера не проверен',
					['path' => $this->sheets[$this->state['sheetIndex']]['PATH'] ?? '', 'row' => $this->state['lastRow'] + 1, 'byte_pos' => $this->state['bytePos'], 'ms' => round((microtime(true) - $__t) * 1000, 2), 'seq' => $__seq]
				);
			} else {
				$this->dbg('row:scan_ok', ['seq' => $__seq, 'row' => $__rowNo, 'byte_pos' => $__bytePos0, 'item_end' => $__itemEnd, 'item_bytes' => $__itemEnd - $__bytePos0, 'ms' => round((microtime(true) - $__t) * 1000, 2)]);
			}
		} else {
			// многобайтовые кодировки (UTF-16/32): лимит гигантских элементов
			// работает и для них — raw-сканер по байтовым паттернам тегов
			// (байтовый курсор для позиционирования reader недоступен, но
			// для оценки размера элемента он не нужен)
			$__itemEnd = $this->scanItemEndMb($this->state['bytePos'], $segments);
			if ($__itemEnd < 0 && !$this->mbScanFailed) {
				// сканер не нашел конец элемента (не EOF): позиция курсора
				// недостоверна — проверки размера отключаются (fail-safe:
				// ложный пропуск валидной строки опаснее снятой защиты)
				$this->mbScanFailed = true;
				\Awz\Allxls\Logger::info(
					'FastXmlReader: mb-сканер не определил конец элемента — контроль размера отключен',
					['path' => $this->sheets[$this->state['sheetIndex']]['PATH'] ?? '', 'row' => $this->state['lastRow'] + 1, 'byte_pos' => $this->state['bytePos']]
				);
			}
		}
		if ($__itemEnd >= 0 && ($__itemEnd - $this->state['bytePos']) > self::ITEM_MAX_BYTES) {
			$__itemSkip = true;
			\Awz\Allxls\Logger::warning(
				'FastXmlReader: пропущен гигантский элемент листа (превышен лимит размера)',
				[
					'row' => $this->state['lastRow'] + 1,
					'byte_pos' => $this->state['bytePos'],
					'item_bytes' => $__itemEnd - $this->state['bytePos'],
					'limit' => self::ITEM_MAX_BYTES,
					'encoding' => $this->trackByte ? 'single-byte' : $this->mbEncoding(),
				]
			);
		}
		if ($__itemSkip) {
			// пропускаем тело элемента (reader встанет после закрывающего тега),
			// значения — только атрибуты самого элемента листа
			$__t = microtime(true);
			$values = [];
			if ($this->reader->hasAttributes) {
				while ($this->reader->moveToNextAttribute()) {
					$attrName = $this->reader->localName;
					if ($attrName === '' || $attrName === 'xmlns') continue;
					$this->addValue(
						$values,
						$this->makeKey([$segments[count($segments) - 1], $attrName], true),
						(string)$this->reader->value
					);
				}
				$this->reader->moveToElement();
			}
			$this->skipItemBody($this->reader);
			$this->dbgPhase('skip_body', $__t);
			$this->dbg('row:giant_skipped', ['seq' => $__seq, 'row' => $__rowNo, 'ms' => round((microtime(true) - $__t) * 1000, 2)]);
		} else {
			$__t = microtime(true);
			$values = $this->readItem($this->reader, $segments);
			$this->dbgPhase('read_item', $__t);
			$this->dbg('row:read_item', ['seq' => $__seq, 'row' => $__rowNo, 'keys' => count($values), 'ms' => round((microtime(true) - $__t) * 1000, 2)]);
		}
		if ($this->readerEof) {
			// EOF внутри тела элемента (файл оборван): читатель дальше не
			// сдвинется — это последний элемент листа
			$this->state['done'] = true;
		}
		// байтовый курсор: позиция сразу после закрывающего тега прочитанного
		// элемента (последний обработанный байт) — между хитами чтение
		// продолжается с нее без промотки (как у CSV)
		if ($this->trackByte) {
			// конец текущего элемента уже найден первым сканом (оценка размера) —
			// повторный scanItemEnd от старого bytePos сбрасывал буфер и
			// пересканировал элемент заново (двойная работа на каждой строке)
			$pos = ($__itemEnd >= 0 && $this->trackByte) ? $__itemEnd : $this->scanItemEnd($this->state['bytePos'], $segments);
			if ($pos < 0) {
				// закрывающий тег не найден (обрыв файла/битая позиция/упор в
				// лимит скана): аварийный ресинк — потоковый поиск конца
				// элемента счетчиком глубины leaf-тега (без накопления буфера),
				// курсор ставится на начало следующего элемента; если ресинк
				// не помог — курсор остается на предыдущей позиции (элемент
				// будет перечитан; дедуп по хешу не даст дубля)
				$oldPos = (int)$this->state['bytePos'];
				$resync = $this->rescanItemEnd($oldPos, (string)$segments[count($segments) - 1]);
				if ($resync > $oldPos) {
					$this->state['bytePos'] = $resync;
					\Awz\Allxls\Logger::warning(
						'FastXmlReader: конец элемента не найден основным сканом — курсор восстановлен аварийным сканом',
						[
							'path' => $this->sheets[$this->state['sheetIndex']]['PATH'] ?? '',
							'byte_pos' => $oldPos,
							'resync_pos' => $resync,
							'skipped_mb' => round(($resync - $oldPos) / 1048576, 2),
							'last_row' => $this->state['lastRow'],
						]
					);
				} else {
					\Awz\Allxls\Logger::warning(
						'FastXmlReader: закрывающий тег элемента листа не найден — курсор сохранен на предыдущей позиции',
						['path' => $this->sheets[$this->state['sheetIndex']]['PATH'] ?? '', 'byte_pos' => $this->state['bytePos'], 'last_row' => $this->state['lastRow']]
					);
				}
			} else {
				$this->state['bytePos'] = $pos;
			}
		} elseif (!$this->mbScanFailed && $__itemEnd >= 0) {
			// многобайтовые кодировки: байтовая позиция используется ТОЛЬКО
			// для оценки размера следующего элемента (лимит гигантских узлов),
			// reader позиционируется промоткой с начала (isByteScanFile()=false)
			$this->state['bytePos'] = $__itemEnd;
		}
		$this->state['lastRow']++;
		$rowNum = $this->state['lastRow'];
		$data = $this->alignRow($values);
		$__totalMs = round((microtime(true) - $this->dbgRowT0) * 1000, 2);
		if ($__totalMs > 1000) {
			// медленная строка — фиксируется ВСЕГДА (не только в dbg-режиме):
			// именно такие строки умирают по max_execution_time
			\Awz\Allxls\Logger::warning(
				'FastXmlReader: медленная строка (риск max_execution_time)',
				[
					'seq' => $__seq, 'row' => $rowNum, 'ms' => $__totalMs,
					'byte_pos' => $__bytePos0, 'next_byte_pos' => (int)$this->state['bytePos'],
					'item_bytes' => (int)$this->state['bytePos'] - $__bytePos0,
					'row_memory_mb' => round(memory_get_usage(true) / 1048576, 2),
					'row_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
				]
			);
		}
		$this->dbg('row:done', [
			'seq' => $__seq, 'row' => $rowNum, 'ms' => $__totalMs,
			'byte_pos' => $__bytePos0, 'next_byte_pos' => (int)$this->state['bytePos'],
			'keys' => count($data),
			'rows_total_ms' => round(array_sum($this->dbgTimers), 2),
		]);
		return ['row' => $rowNum, 'data' => $data];
	}

	/**
	 * Разовое чтение шапки и сэмплов всех листов.
	 * Возвращает по каждому листу ROWS[1..N]: строка 1 — список колонок
	 * (union ключей первых $maxItems элементов), строки 2..N+1 — данные.
	 *
	 * @param int $maxItems сколько элементов прочитать для шапки/сэмплов
	 * @return array[]
	 */
	public function readSheetsHead(int $maxItems = 30): array
	{
		$maxItems = max(1, $maxItems);
		$this->namesMap = [];
		$this->tagAttrs = [];
		$this->tagNames = [];
		$this->headNamedCount = [];
		$this->collectNames = true;
		$result = [];
		foreach ($this->sheets as $index => $sheet) {
			$segments = $sheet['SEGMENTS'];
			$keys = [];
			$matrix = []; // [itemId => [key => value]]
			$reader = $this->openStream($segments);
			$count = 0;
			if ($reader) {
				while ($count < $maxItems && $this->seekNextItem($reader, $segments)) {
					$values = $this->readItem($reader, $segments);
					foreach (array_keys($values) as $k) {
						if (!in_array($k, $keys, true)) $keys[] = $k;
					}
					$matrix[] = $values;
					$count++;
				}
				$reader->close();
			}
			$rows = [1 => $keys];
			foreach ($matrix as $i => $values) {
				$row = [];
				foreach ($keys as $k) {
					$row[] = (string)($values[$k] ?? '');
				}
				$rows[$i + 2] = $row;
			}
			$result[] = [
				'INDEX' => $index,
				'NAME'  => (string)$sheet['NAME'],
				'ROWS'  => $rows,
			];
		}
		return $result;
	}

	/**
	 * Union ключей первых 30 элементов листа (для openSheet без setKeys)
	 */
	protected function sheetHeaderKeys(int $sheetIndex): array
	{
		if (!isset($this->sheets[$sheetIndex])) return [];
		$segments = $this->sheets[$sheetIndex]['SEGMENTS'];
		$keys = [];
		$reader = $this->openStream($segments);
		if ($reader) {
			$count = 0;
			while ($count < 30 && $this->seekNextItem($reader, $segments)) {
				$values = $this->readItem($reader, $segments);
				foreach (array_keys($values) as $k) {
					if (!in_array($k, $keys, true)) $keys[] = $k;
				}
				$count++;
			}
			$reader->close();
		}
		return $keys;
	}

	/**
	 * Выравнивание карты значений строки под порядок ключей колонок
	 */
	protected function alignRow(array $values): array
	{
		$row = [];
		if ($this->keys) {
			foreach ($this->keys as $k) {
				$row[] = (string)($values[$k] ?? '');
			}
			return $row;
		}
		return array_values(array_map('strval', $values));
	}

	/**
	 * Открытие потока XML с приведением кодировки к UTF-8 (по encoding из декларации)
	 */
	protected function openStream(array $segments)
	{
		if (!is_file($this->absPath)) {
			return null;
		}
		$uri = $this->absPath;
		$head = '';
		$fh = @fopen($this->absPath, 'rb');
		if ($fh) {
			$head = (string)fread($fh, 2048);
			fclose($fh);
		}
		if (preg_match('/encoding\s*=\s*["\']([^"\']+)["\']/i', $head, $m)) {
			$enc = strtoupper(trim($m[1]));
			if ($enc !== '' && !in_array($enc, ['UTF-8', 'UTF8'], true)) {
				// имя кодировки для iconv-фильтра (CP1251, WINDOWS-1251, KOI8-R...)
				$filterEnc = str_replace(['/', '\\'], ['-'], $enc);
				$uri = 'php://filter/read=convert.iconv.'.$filterEnc.'.UTF-8/resource='.str_replace('\\', '/', $this->absPath);
			}
		}
		$reader = new \XMLReader();
		if (!$reader->open($uri, null, LIBXML_NOWARNING | LIBXML_NOERROR)) {
			$this->dbg('openStream:failed', ['uri' => mb_substr($uri, 0, 300)]);
			return null;
		}
		$this->elemStack = [];
		$this->readerEof = false;
		return $reader;
	}

	/**
	 * Позиционирование reader на START_ELEMENT следующего элемента листа
	 * (элемент = сегмент пути на нужной глубине).
	 *
	 * @return bool false — элементов больше нет
	 */
	protected function seekNextItem(\XMLReader $reader, array $segments): bool
	{
		if ($this->readerEof) {
			return false;
		}
		$depth = count($segments);
		$leaf = $segments[$depth - 1];
		$stack = &$this->elemStack;
		$__dbgReads = 0;
		// reader может уже стоять на ELEMENT (после collectElement курсор —
		// на узле, следующем за закрывающим тегом прочитанного элемента)
		$current = $reader->nodeType;
		while (true) {
			if ($this->dbgEnabled) {
				$__dbgReads++;
				if ($__dbgReads % 50000 === 0) {
					$this->dbg('seekNextItem:progress', ['reads' => $__dbgReads, 'stack_depth' => count($stack)]);
				}
			}
			if ($current === \XMLReader::ELEMENT) {
				// самозакрытый тег: может быть элементом листа (только атрибуты)
				if ($reader->isEmptyElement) {
					$cln = $reader->localName;
					$cnt = count($stack);
					if ($cnt >= $depth - 1
						&& $depth >= 1
						&& $cln === $leaf
						&& !array_diff_assoc(array_slice($segments, 0, $depth - 1), array_slice($stack, -$depth + 1))
					) {
						return true;
					}
				} else {
					$cln = $reader->localName;
					$stack[] = $cln;
					$cnt = count($stack);
					// лист — повторяющийся элемент по СУФФИКСУ пути:
					// offers->offer матчится и внутри <shop><offers>; items->item — на любом уровне
					if ($cnt >= $depth
						&& $cln === $leaf
						&& !array_diff_assoc($segments, array_slice($stack, -$depth))
					) {
						// элемент будет потреблен collectElement (END не пройдет
						// через seekNextItem) — снимаем его со стека
						array_pop($stack);
						return true;
					}
				}
			} elseif ($current === \XMLReader::END_ELEMENT) {
				array_pop($stack);
			}
			if (!$reader->read()) {
				$this->readerEof = true;
				$this->dbg('seekNextItem:eof', ['reads' => $__dbgReads, 'stack_depth' => count($stack)]);
				return false;
			}
			$current = $reader->nodeType;
		}
	}

	/**
	 * Пропуск тела текущего элемента (reader стоит на его START_ELEMENT).
	 * По завершении reader стоит на узле после закрывающего тега.
	 */
	protected function skipItemBody(\XMLReader $reader): void
	{
		if ($reader->isEmptyElement) {
			if (!$reader->read()) {
				$this->readerEof = true;
			}
			return;
		}
		// C-level пропуск всего поддерева элемента (без PHP-цикла и сборки ключей/транслита) —
		// используется в getTotalRows и промотке openSheet: там значения не нужны
		if (!$reader->next()) {
			$this->readerEof = true;
		}
	}

	/**
	 * Чтение флэт-карты значений текущего элемента (reader стоит на его START_ELEMENT).
	 * Атрибуты элемента -> leaf_attrключ, текст и вложенные теги -> рекурсивно.
	 * Дополнительно формируются динамические ключи вида тег@атрибут (все атрибуты,
	 * включая name) — <warehouse name="Самара" unit="шт">5</warehouse>
	 * -> warehouse@name, warehouse@unit. Ключ тег@value не формируется —
	 * текст тега и так есть в ключе тега (дубликат).
	 *
	 * @return array [key => value] (повторы склеены разделителем)
	 */
	protected function readItem(\XMLReader $reader, array $segments): array
	{
		$leafTag = (string)$segments[count($segments) - 1];
		$leaf = $this->makeKey([$leafTag]);
		$leafTagKey = $leaf; // имя тега без учета name — для динамических ключей тег@*
		$values = [];
		$jsonValues = []; // именованные вложенные теги: [тег => список объектов]
		$namedCount = []; // счетчик именованных элементов по тегам (лимит динамических ключей)
		$leafNameAttr = '';
		$leafAttrs = []; // атрибуты элемента листа кроме name
		$leafGeneric = []; // все атрибуты элемента (для динамических ключей тег@атрибут)
		if ($reader->hasAttributes) {
			while ($reader->moveToNextAttribute()) {
				$attrName = $reader->localName;
				if ($attrName === '' || $attrName === 'xmlns') continue;
				$leafGeneric[$attrName] = (string)$reader->value;
				if ($attrName === $this->nameAttr) {
					$leafNameAttr = trim((string)$reader->value);
					continue;
				}
				$leafAttrs[$attrName] = (string)$reader->value;
			}
			$reader->moveToElement();
		}
		foreach ($leafGeneric as $attrName => $attrValue) {
			// динамические ключи вида warehouse@name, warehouse@unit
			$this->addValue($values, $leafTagKey.'@'.$attrName, $attrValue);
		}
		if ($this->collectNames) {
			// наблюдаемые атрибуты тега — для подсказок динамических колонок в UI
			$this->tagAttrs[$leafTagKey] = $this->tagAttrs[$leafTagKey] ?? [];
			foreach ($leafGeneric as $attrName => $attrValue) {
				if (!in_array($attrName, $this->tagAttrs[$leafTagKey], true)) {
					$this->tagAttrs[$leafTagKey][] = $attrName;
				}
			}
		}
		$leafOverLimit = false;
		if ($leafNameAttr !== '') {
			// именованный элемент листа: ключи от имени тега
			// <warehouse name="Самара" unit="шт">5</warehouse> -> warehouse_samara, warehouse_samara_unit
			$leaf = $this->makeKey([ProfilesHelper::transliterate($leafTag), ProfilesHelper::transliterate($leafNameAttr)]);
			// динамические ключи сверх лимита не формируются (значение идет
			// только в общие ключи тега и JSON-агрегат); пользовательские
			// колонки (forcedKeys) формируются всегда
			$leafOverLimit = $this->isNamedOverLimit($leafTagKey, $leaf, $namedCount);
			if ($this->collectNames) {
				$this->namesMap[$leaf] = $leafNameAttr;
				// наблюдаемое название именованного элемента (для подсказок UI)
				$this->recordTagName($leafTagKey, $leafNameAttr, array_keys($leafGeneric));
			}
			if (!$leafOverLimit) {
				foreach ($leafAttrs as $attrName => $attrValue) {
					$this->addValue($values, $this->makeKey([$leaf, $attrName], true), $attrValue);
				}
			}
		} else {
			foreach ($leafAttrs as $attrName => $attrValue) {
				$this->addValue($values, $this->makeKey([$leaf, $attrName], true), $attrValue);
			}
		}
		// текст элемента и вложенные теги
		if ($reader->isEmptyElement) {
			// самозакрытый элемент листа — cursor двигаем дальше
			if (!$reader->read()) {
				$this->readerEof = true;
			}
		} else {
			$text = $this->collectElement($reader, $leaf, $values, $jsonValues, $namedCount, $leafTagKey);
			if ($text !== '') {
				if (!$leafOverLimit) {
					$this->addValue($values, $leaf, $text);
				}
				if ($leafNameAttr !== '') {
					// общий ключ тега: warehouse
					$this->addValue($values, $this->makeKey([ProfilesHelper::transliterate($leafTag)]), $text);
					// объект для JSON-агрегата: {"name":"Самара","unit":"шт","value":5}
					$jsonObj = ['name' => $leafNameAttr];
					foreach ($leafAttrs as $attrName => $attrValue) {
						$jsonObj[$attrName] = $attrValue;
					}
					$jsonObj['value'] = is_numeric($text) ? ($text + 0) : $text;
					$jsonValues[$leafTag][] = $jsonObj;
				}
			}
		}
		// у тега category колонка parentId присутствует всегда (пусто, если атрибута нет)
		if (mb_strtolower($leafTag) === 'category') {
			$pidKey = $this->makeKey([$leaf, 'parentId'], true);
			if (!isset($values[$pidKey])) {
				$values[$pidKey] = '';
			}
		}
		// склейка повторов
		foreach ($values as $key => $val) {
			if (is_array($val)) {
				$values[$key] = implode($this->repeatDelim, array_map('trim', $val));
			}
		}
		// JSON-агрегаты именованных тегов: warehouse_json
		foreach ($jsonValues as $tagName => $list) {
			if (empty($list)) continue;
			$key = $this->makeKey([ProfilesHelper::transliterate((string)$tagName)]) . '_json';
			$values[$key] = json_encode($list, JSON_UNESCAPED_UNICODE);
		}
		return $values;
	}

	/**
	 * Карта именованных колонок: ключ (tag_translitname) => исходное значение
	 * атрибута name (реальное название на русском). Заполняется при чтении
	 * элементов (readSheetsHead/readNextRow), сбрасывается в readSheetsHead.
	 */
	public function getNamesMap(): array
	{
		return $this->namesMap;
	}

	/**
	 * Сбор значений вложенного элемента (reader стоит на его START_ELEMENT).
	 * Текст элемента сохраняется под ключом prefix, вложенные теги — prefix_Тег
	 * (+ атрибуты как prefix_тег_attrимя, имя атрибута сохраняется как в XML).
	 * Дополнительно для каждого вложенного тега формируются динамические ключи
	 * вида путь_тег@атрибут (все атрибуты, включая name) — структурный префикс
	 * пути как у обычных ключей ($genericPrefix):
	 * <offer><warehouse name="Самара" unit="шт">5</warehouse> (лист offer) ->
	 *   offer_warehouse (структурный тег), warehouse (общий тег), warehouse_samara (текст),
	 *   warehouse_samara_unit (атрибут), offer_warehouse@name, offer_warehouse@unit;
	 * каждый такой элемент добавляется в $jsonValues[тег] для агрегата warehouse_json.
	 * Динамические ключи именованных элементов (warehouse_samara*) ограничены
	 * maxRepeats на тег в строке: элементы сверх лимита дают значения только
	 * в общие ключи (warehouse, offer_warehouse@*) и JSON-агрегат.
	 * Возвращает текст самого элемента; reader после — на узле после закрывающего тега.
	 */
	protected function collectElement(\XMLReader $reader, string $prefix, array &$values, array &$jsonValues = [], array &$namedCount = [], string $genericPrefix = ''): string
	{
		$name = $reader->localName;
		$text = '';
		$depth = 0; // одноименные вложенные теги
		if ($reader->isEmptyElement) {
			// самозакрытый вложенный элемент — атрибуты уже собраны вызывающим кодом
			$reader->read();
			return $text;
		}
		if (!$reader->read()) {
			// файл оборван сразу после открывающего тега — тела элемента нет
			$this->readerEof = true;
			return $text;
		}
		while (true) {
			$type = $reader->nodeType;
			if ($type === \XMLReader::END_ELEMENT && $reader->localName === $name) {
				if ($depth > 0) {
					$depth--;
					if (!$reader->read()) break;
					continue;
				}
				$reader->read();
				break;
			}
			if ($type === \XMLReader::ELEMENT) {
				$childName = $reader->localName;
				$childPrefix = $this->makeKey([$prefix, $childName]);
				// структурный ключ тега (как у обычных колонок: offer_warehouse) —
				// для динамических ключей тег@атрибут и подсказок UI
				$childTagKey = $genericPrefix !== ''
					? $this->makeKey([$genericPrefix, $childName])
					: $this->makeKey([$childName]);
				$nameAttr = '';
				$childAttrs = []; // атрибуты кроме name: [имя => значение]
				$childGeneric = []; // все атрибуты (для динамических ключей тег@атрибут)
				if ($reader->hasAttributes) {
					while ($reader->moveToNextAttribute()) {
						$attrName = $reader->localName;
						if ($attrName === '' || $attrName === 'xmlns') continue;
						$childGeneric[$attrName] = (string)$reader->value;
						if ($attrName === $this->nameAttr) {
							// <param name="длина">10</param> -> ключ param_dlina
							$nameAttr = trim((string)$reader->value);
							continue;
						}
						$childAttrs[$attrName] = (string)$reader->value;
					}
					$reader->moveToElement();
				}
				foreach ($childGeneric as $attrName => $attrValue) {
					// динамические ключи вида offer_warehouse@name, offer_warehouse@unit
					$this->addValue($values, $childTagKey.'@'.$attrName, $attrValue);
				}
				if ($this->collectNames) {
					// наблюдаемые атрибуты тега — для подсказок динамических колонок в UI
					$this->tagAttrs[$childTagKey] = $this->tagAttrs[$childTagKey] ?? [];
					foreach ($childGeneric as $attrName => $attrValue) {
						if (!in_array($attrName, $this->tagAttrs[$childTagKey], true)) {
							$this->tagAttrs[$childTagKey][] = $attrName;
						}
					}
				}
			if ($nameAttr !== '') {
				// именованный элемент: ключи формируются от имени тега (без префикса родителя)
				$childPrefix = $this->makeKey([ProfilesHelper::transliterate($childName), ProfilesHelper::transliterate($nameAttr)]);
				// динамические ключи сверх лимита не формируются;
				// пользовательские колонки (forcedKeys) формируются всегда
				$namedOverLimit = $this->isNamedOverLimit($childTagKey, $childPrefix, $namedCount);
				if ($this->collectNames) {
					$this->namesMap[$childPrefix] = $nameAttr;
					// наблюдаемое название именованного элемента (для подсказок UI)
					$this->recordTagName($childTagKey, $nameAttr, array_keys($childGeneric));
				}
				if (!$namedOverLimit) {
					foreach ($childAttrs as $attrName => $attrValue) {
						// <warehouse name="Самара" unit="шт"> -> warehouse_samara_unit
						$this->addValue($values, $this->makeKey([$childPrefix, $attrName], true), $attrValue);
					}
				}
			} else {
				$namedOverLimit = false;
				foreach ($childAttrs as $attrName => $attrValue) {
					$this->addValue($values, $this->makeKey([$childPrefix, $attrName], true), $attrValue);
				}
			}
			$childText = $this->collectElement($reader, $childPrefix, $values, $jsonValues, $namedCount, $childTagKey);
			if ($this->readerEof) {
				// EOF внутри вложенного элемента: reader не сдвинулся —
				// дальше читать нечего (иначе вечный цикл на stale-узле)
				break;
			}
			if ($childText !== '') {
				if (!$namedOverLimit) {
					$this->addValue($values, $childPrefix, $childText);
				}
				if ($nameAttr !== '') {
						// общий ключ тега: все значения именованных элементов warehouse
						$this->addValue($values, $this->makeKey([ProfilesHelper::transliterate($childName)]), $childText);
						// объект для JSON-агрегата: {"name":"Самара","unit":"шт","value":5}
						$jsonObj = ['name' => $nameAttr];
						foreach ($childAttrs as $attrName => $attrValue) {
							$jsonObj[$attrName] = $attrValue;
						}
						$jsonObj['value'] = is_numeric($childText) ? ($childText + 0) : $childText;
						$jsonValues[$childName][] = $jsonObj;
					}
				}
				// у тега category колонка parentId присутствует всегда (пусто, если атрибута нет)
				if ($nameAttr === '' && mb_strtolower($childName) === 'category') {
					$pidKey = $this->makeKey([$childPrefix, 'parentId'], true);
					if (!isset($values[$pidKey])) {
						$values[$pidKey] = '';
					}
				}
				continue;
			}
			if ($type === \XMLReader::TEXT || $type === \XMLReader::CDATA) {
				// защита по памяти: гигантский текстовый узел не копим целиком
				if (strlen($text) < self::VALUE_MAX_BYTES) {
					$text .= (string)$reader->value;
				}
			}
			if (!$reader->read()) {
				$this->readerEof = true;
				break;
			}
		}
		return trim($text);
	}

	/**
	 * Наблюдаемые атрибуты по тегам (тег => [имена атрибутов]) — заполняется
	 * при чтении шапки (readSheetsHead); используется для подсказок
	 * динамических колонок (тег@атрибут) в UI шага 3.
	 */
	public function getTagAttrs(): array
	{
		return $this->tagAttrs;
	}

	/**
	 * Наблюдаемые названия именованных элементов по тегам — заполняется
	 * при чтении шапки (readSheetsHead): тег => [транслит названия =>
	 * ['NAME' => исходное название, 'ATTRS' => [имена атрибутов экземпляра]]].
	 * Используется для подсказок динамических колонок значений
	 * (param_dlina, param_nominalnoe_napryazhenie_unit) в UI шага 3.
	 */
	public function getTagNames(): array
	{
		return $this->tagNames;
	}

	/**
	 * Регистрация экземпляра именованного элемента (только при чтении шапки):
	 * транслит названия -> исходное название + список атрибутов экземпляра.
	 */
	protected function recordTagName(string $tagKey, string $nameValue, array $attrNames): void
	{
		if (!$this->collectNames) return;
		$nameValue = trim($nameValue);
		if ($nameValue === '') return;
		$trans = ProfilesHelper::transliterate($nameValue);
		if ($trans === '') return;
		if (!isset($this->tagNames[$tagKey][$trans])) {
			$this->tagNames[$tagKey][$trans] = ['NAME' => $nameValue, 'ATTRS' => []];
		}
		foreach ($attrNames as $attrName) {
			if ($attrName === '' || !in_array($attrName, $this->tagNames[$tagKey][$trans]['ATTRS'], true)) {
				$this->tagNames[$tagKey][$trans]['ATTRS'][] = $attrName;
			}
		}
	}

	/**
	 * Проверка лимита динамических ключей именованных элементов (maxRepeats):
	 * при чтении шапки лимит действует на весь union шапки (первые N ключей
	 * тега по всем сканируемым элементам — иначе колонки листа забиваются
	 * сотнями param_*), при построчном чтении — на каждую строку отдельно.
	 * Пользовательские колонки (forcedKeys) лимит не учитывают.
	 */
	protected function isNamedOverLimit(string $tagKey, string $namedKey, array &$namedCount): bool
	{
		if ($this->collectNames) {
			$this->headNamedCount[$tagKey] = ($this->headNamedCount[$tagKey] ?? 0) + 1;
			return $this->headNamedCount[$tagKey] > $this->maxRepeats
				&& !isset($this->forcedKeys[$namedKey]);
		}
		$namedCount[$tagKey] = ($namedCount[$tagKey] ?? 0) + 1;
		return $namedCount[$tagKey] > $this->maxRepeats
			&& !isset($this->forcedKeys[$namedKey]);
	}

	/**
	 * Ключ колонки: имя атрибута сохраняется как в XML (category_parentId),
	 * склейка сегментов "_"
	 * @param string[] $parts
	 */
	protected function makeKey(array $parts, bool $isAttr = false): string
	{
		$lastIdx = count($parts) - 1;
		foreach ($parts as $i => $part) {
			if ($isAttr && $i === $lastIdx) {
				$parts[$i] = trim((string)$part);
			} else {
				$parts[$i] = strtolower(preg_replace('/[^A-Za-z0-9]/', '_', (string)$part));
			}
		}
		$result = trim(implode('_', array_filter($parts, function ($v) { return $v !== ''; })), '_');
		return str_replace('__', '_', $result);
	}

	/**
	 * Добавление значения с накоплением повторов
	 */
	protected function addValue(array &$values, string $key, string $value): void
	{
		if ($key === '') return;
		if (strlen($value) > self::VALUE_MAX_BYTES) {
			$value = substr($value, 0, self::VALUE_MAX_BYTES).'...';
		}
		if (isset($values[$key])) {
			if (is_array($values[$key])) {
				$values[$key][] = $value;
			} else {
				$values[$key] = [$values[$key], $value];
			}
		} else {
			$values[$key] = $value;
		}
	}

	/**
	 * Файл с однобайтовой ASCII-прозрачной кодировкой (UTF-8, CP1251, KOI8-R
	 * и др.): байтовый курсор корректен, так как закрывающий тег элемента
	 * листа ('</offer>') — чистый ASCII и побайтово одинаков в этих кодировках.
	 * Для многобайтовых (UTF-16/UTF-32 — ASCII в 2/4 байта) курсор неприменим.
	 */
	protected function isByteScanFile(): bool
	{
		$fh = @fopen($this->absPath, 'rb');
		if (!$fh) {
			return false;
		}
		$head = (string)fread($fh, 2048);
		fclose($fh);
		// BOM: в UTF-16/32 декларация encoding записана с паддингом и
		// регуляркой не находится — кодировку определяем по BOM явно
		$bom = substr($head, 0, 4);
		if (str_starts_with($bom, "\xFF\xFE\x00\x00")
			|| str_starts_with($bom, "\x00\x00\xFE\xFF")
			|| str_starts_with($bom, "\xFF\xFE")
			|| str_starts_with($bom, "\xFE\xFF")) {
			return false;
		}
		if (preg_match('/encoding\s*=\s*["\']([^"\']+)["\']/i', $head, $m)) {
			$enc = strtoupper(trim($m[1]));
			$enc = str_replace(['/', '\\', '-', ' '], '', $enc);
			if (str_starts_with($enc, 'UTF16') || str_starts_with($enc, 'UTF32')) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Поиск байтового конца текущего элемента листа (байтовый курсор):
	 * от позиции $from строковым лексером (без XML-парсинга) ищется
	 * закрывающий тег элемента листа ('</offer>' для offers->offer),
	 * с учетом вложенности одноименных тегов и родителей пути (матчинг
	 * по суффиксу стека — как в seekNextItem). Стек сеется родителями пути:
	 * позиция $from находится внутри контекста родителей (после закрывающего
	 * тега предыдущего элемента листа), родители снова открывшиеся после
	 * этой точки допушатся штатно — суффикс-матчинг их и так находит.
	 * Для самозакрытого элемента листа ('<offer/>') концом считается сам тег.
	 *
	 * Буфер лексера персистентный: вызов с $from = текущий курсор продолжает
	 * скан без чтения файла (элемент уже в буфере); позиция за курсором
	/**
	 * Аварийный ресинк байтового курсора после сбоя scanItemEnd (гигантский
	 * элемент / потеря синхронизации лексера): потоковый поиск конца элемента
	 * листа счётчиком глубины leaf-тега. Буфер НЕ накапливается (чанки 256К,
	 * хвост переноса 1К) — память не растет с размером элемента.
	 *
	 * Найденное смещение — байт сразу после '>' закрывающего тега (начало
	 * следующего элемента). Комментарии/CDATA/PI/DOCTYPE пропускаются целиком
	 * (в их тексте '<' не считается разметкой). Вложенные одноименные теги
	 * учитываются в глубину; при десинхронизации допускается «висячий»
	 * закрывающий тег при глубине 0 — принимается как конец текущего элемента.
	 *
	 * @param int $from байтовое смещение начала поиска
	 * @param string $leafTag имя элемента листа (без префикса namespace)
	 * @return int смещение сразу после закрывающего тега, -1 — не найдено
	 */
	protected function rescanItemEnd(int $from, string $leafTag): int
	{
		if (!is_file($this->absPath) || $from < 0) {
			return -1;
		}
		$fh = @fopen($this->absPath, 'rb');
		if (!$fh) {
			return -1;
		}
		$size = (int)@filesize($this->absPath);
		if ($from >= $size) {
			fclose($fh);
			return -1;
		}
		fseek($fh, $from);
		$leafLocal = strtolower((string)preg_replace('/^[^:]+:/', '', trim($leafTag)));
		$chunkSize = 262144;
		$buf = '';
		$bufStart = $from; // абсолютное смещение байта $buf[0]
		$i = 0; // курсор разбора внутри $buf
		$depth = 0;
		$res = -1;
		while ($res < 0) {
			$chunk = (string)fread($fh, $chunkSize);
			if ($chunk === '') {
				break; // EOF: закрывающий тег не найден (файл оборван)
			}
			$buf .= $chunk;
			$n = strlen($buf);
			while ($i < $n) {
				if ($buf[$i] !== '<') {
					$nx = strpos($buf, '<', $i);
					$i = ($nx === false) ? $n : $nx;
					continue;
				}
				// спец-конструкции: содержимое целиком игнорируется
				if (substr($buf, $i + 1, 3) === '!--') {
					$e = strpos($buf, '-->', $i + 4);
					if ($e === false) {
						$i = $n; // переносится целиком (маленький токен)
						break;
					}
					$i = $e + 3;
					continue;
				}
				if (substr($buf, $i + 1, 8) === '[CDATA[') {
					$e = strpos($buf, ']]>', $i + 9);
					if ($e === false) {
						$i = $n;
						break;
					}
					$i = $e + 3;
					continue;
				}
				if ($buf[$i + 1] === '?') {
					$e = strpos($buf, '?>', $i + 2);
					if ($e === false) {
						$i = $n;
						break;
					}
					$i = $e + 2;
					continue;
				}
				if ($buf[$i + 1] === '!') {
					// DOCTYPE и прочие <!..> — до '>'
					$e = strpos($buf, '>', $i + 2);
					if ($e === false) {
						$i = $n;
						break;
					}
					$i = $e + 1;
					continue;
				}
				// тег открытия/закрытия: имя до whitespace/'/'/'>'
				$j = ($buf[$i + 1] === '/') ? $i + 2 : $i + 1;
				$k = $j;
				while ($k < $n && preg_match('/[^\s\/>]/', $buf[$k])) {
					$k++;
				}
				$gt = strpos($buf, '>', $k);
				if ($gt === false || $k >= $n) {
					// неполный тег — переносим его целиком в начало окна
					$buf = ($i > 0) ? substr($buf, $i) : $buf;
					$bufStart += $i;
					$i = 0;
					// защита: гигантский незакрытый тег — abort
					if (strlen($buf) > $chunkSize) {
						break 2;
					}
					break;
				}
				$tagEnd = $gt + 1;
				$selfClose = ($buf[$gt - 1] === '/' && $gt - 1 > $i);
				if ($k > $j) {
					$name = strtolower(substr($buf, $j, $k - $j));
					$nameLocal = (string)preg_replace('/^[^:]+:/', '', $name);
					if ($nameLocal === $leafLocal) {
						if ($buf[$i + 1] === '/') {
							if ($depth > 0) {
								$depth--;
							}
							if ($depth <= 0) {
								// конец элемента листа: байт сразу после '>'
								$res = $bufStart + $tagEnd;
								break;
							}
						} elseif (!$selfClose) {
							$depth++;
						}
					}
				}
				$i = $tagEnd;
			}
			if ($i >= $n) {
				// потребленное отбрасывается, переносится только незавершенный хвост
				$keep = ($n > 0 && $buf[$n - 1] === '<') ? 1 : 0;
				$bufStart += $n - $keep;
				$buf = ($keep > 0) ? substr($buf, $n - $keep) : '';
				$i = 0;
			}
		}
		fclose($fh);
		return $res;
	}

	/**
	 * Потоковый скан конца элемента листа (с буфером rawBuf, переносимым
	 * между вызовами): ищет закрывающий тег leaf с учетом вложенности.
	 *
	 * (после close/смены листа/невалидной позиции) — буфер сбрасывается.
	 *
	 * @param int $from байтовое смещение, с которого начинать скан
	 * @param array $segments путь листа (последний сегмент — сам элемент)
	 * @return int смещение сразу после закрывающего тега, -1 — не найдено
	 */
	protected function scanItemEnd(int $from, array $segments): int
	{
		if (!is_file($this->absPath) || $from < 0) {
			return -1;
		}
		$__dbgT0 = microtime(true);
		$__dbgChunks = 0;
		if ($this->rawFh === null) {
			$this->rawFh = @fopen($this->absPath, 'rb');
			if (!$this->rawFh) {
				return -1;
			}
		}
		$__dbgContinued = ($from === $this->rawBufStart + $this->rawBufPos);
		if ($from !== $this->rawBufStart + $this->rawBufPos) {
			// скан не продолжение текущего буфера — сброс (close/смена листа)
			$this->rawBuf = '';
			$this->rawBufStart = $from;
			$this->rawBufPos = 0;
		}
		$size = (int)@filesize($this->absPath);
		if ($from >= $size) {
			return -1;
		}
		$depth = count($segments);
		$leaf = $segments[$depth - 1];
		$need = $depth - 1;
		$parents = array_slice($segments, 0, $need);
		// стек сеется родителями пути: $from — внутри их контекста
		// (сразу после закрывающего тега предыдущего элемента листа)
		$stack = $parents;
		$openCnt = 0; // размер стека в момент входа в элемент листа
		$needMore = false; // тег не завершен в буфере — докачать данные
		// возобновляемый скан незавершенного тега/CDATA между чанками
		// (координаты — в системе текущего буфера)
		$tagScanFrom = -1;
		$tagQuote = '';
		$cdataScanFrom = -1;
		while (true) {
			if ($this->rawBufPos > 0) {
				// потребленное в начале буфера отбрасывается
				$this->rawBuf = substr($this->rawBuf, $this->rawBufPos);
				$this->rawBufStart += $this->rawBufPos;
				$this->rawBufPos = 0;
			}
			if ($this->rawBuf === '' || $needMore) {
				// в буфере нет данных или тег не завершен — читаем следующий чанк
				// предохранитель: незакрытый элемент листа (битая позиция/кривой
				// файл) иначе копит буфер до конца файла и скан уходит в O(n²) —
				// fatal по max_execution_time в findTagEnd
				if (strlen($this->rawBuf) > self::SCAN_BUF_MAX) {
					// дамп байтов: с чего стартовал скан и что в хвосте буфера —
					// по ним видно, где лексер потерял синхронизацию
					\Awz\Allxls\Logger::warning(
						'FastXmlReader: превышен лимит буфера скана конца элемента — скан прерван',
						[
							'path' => $this->sheets[($this->state['sheetIndex'] ?? 0)]['PATH'] ?? '',
							'byte_pos' => $this->state['bytePos'] ?? 0,
							'buf_bytes' => strlen($this->rawBuf),
							'limit' => self::SCAN_BUF_MAX,
							'chunks' => $__dbgChunks,
							'ms' => round((microtime(true) - $__dbgT0) * 1000, 2),
							'continued' => $__dbgContinued,
							'scan_from' => $from,
							'scan_buf_start' => $this->rawBufStart,
							'sample_from' => $this->dbgSample($from, 600),
							'sample_tail' => mb_substr($this->rawBuf, -600),
							'scan_pos' => $this->rawBufStart + $this->rawBufPos,
						]
					);
					$this->dbg('scanItemEnd:guard_trip', [
						'from' => $from, 'buf_bytes' => strlen($this->rawBuf), 'chunks' => $__dbgChunks,
						'ms' => round((microtime(true) - $__dbgT0) * 1000, 2),
					]);
					return -1;
				}
				// докачка идет в КОНЕЦ буфера: ftell должен стоять после
				// уже буферизованного хвоста. Seek на rawBufStart перечитывал
				// хвост повторно — он дублировался в буфере и весь последующий
				// лексер сдвигался на длину хвоста (курсор элемента «уплывал»,
				// при возобновлении дедуп пропускал строки и дублировал элементы)
				$needPos = $this->rawBufStart + strlen($this->rawBuf);
				if (ftell($this->rawFh) !== $needPos) {
					fseek($this->rawFh, $needPos);
				}
				$chunk = fread($this->rawFh, 65536);
				if ($chunk === false || $chunk === '') {
					\Awz\Allxls\Logger::warning(
						'FastXmlReader: скан конца элемента уперся в EOF — закрывающий тег не найден',
						[
							'from' => $from,
							'chunks' => $__dbgChunks,
							'buf_bytes' => strlen($this->rawBuf),
							'ms' => round((microtime(true) - $__dbgT0) * 1000, 2),
							'sample_from' => $this->dbgSample($from, 600),
							'scan_pos' => $this->rawBufStart + $this->rawBufPos,
						]
					);
					return -1;
				}
				$this->rawBuf .= $chunk;
				$__dbgChunks++;
				$this->dbg('scanItemEnd:chunk', [
					'from' => $from, 'chunk_no' => $__dbgChunks,
					'buf_bytes' => strlen($this->rawBuf),
					'resume_tag' => $tagScanFrom, 'resume_cdata' => $cdataScanFrom,
				]);
				$needMore = false;
			}
			$buf = (string)substr($this->rawBuf, $this->rawBufPos);
			$bufStart = $this->rawBufStart + $this->rawBufPos;
			$bufLen = strlen($buf);
			$i = 0;
			while ($i < $bufLen) {
				$lt = strpos($buf, '<', $i);
				if ($lt === false) {
					// '<' в буфере нет — весь буфер потреблен
					$i = $bufLen;
					break;
				}
				// тег начинается с '<' — ищем конец '>' с учетом кавычек
				// (скан возобновляемый: позиция/кавычка сохранены с прошлого чанка)
				if ($tagScanFrom < $lt) {
					$tagScanFrom = $lt;
					$tagQuote = '';
				}
				$tagEnd = $this->findTagEnd($buf, $lt, $bufLen, $tagScanFrom, $tagQuote);
				if ($tagEnd === -1) {
					// тег не завершен в буфере — докачиваем следующий чанк;
					// позиция скана сохраняется (пересчет буфера не нужен)
					$i = $lt;
					$tagScanFrom -= $lt;
					$needMore = true;
					break;
				}
				$tagScanFrom = -1;
				$tagQuote = '';
				$first = $buf[$lt + 1];
				if ($first === '!' || $first === '?') {
					// CDATA / комментарий / DOCTYPE / PI — содержимое не содержит
					// разметки: пропускаем целиком (CDATA может включать '<')
					if (substr($buf, $lt, 9) === '<![CDATA[') {
						$end = strpos($buf, ']]>', max($lt + 9, $cdataScanFrom));
						if ($end === false) {
							$i = $lt;
							$cdataScanFrom = max($cdataScanFrom - $lt, $lt + 9) - $lt;
							$needMore = true;
							break;
						}
						$cdataScanFrom = -1;
						$i = $end + 3;
						continue;
					}
					$i = $tagEnd + 1;
					continue;
				}
				if ($first === '/') {
					// закрывающий тег — снимаем элемент со стека
					$name = $this->tagToken(substr($buf, $lt, $tagEnd - $lt + 1));
					if ($name !== '') {
						for ($k = count($stack) - 1; $k >= 0; $k--) {
							if ($stack[$k] === $name) {
								$stack = array_slice($stack, 0, $k);
								break;
							}
						}
						// стек уронился ниже уровня элемента листа — его тег закрыт
						if ($openCnt > 0 && count($stack) < $openCnt) {
							$this->dbg('scanItemEnd:closed', [
								'from' => $from, 'end' => $bufStart + $tagEnd + 1,
								'item_bytes' => $bufStart + $tagEnd + 1 - $from,
								'chunks' => $__dbgChunks, 'continued' => $__dbgContinued,
								'ms' => round((microtime(true) - $__dbgT0) * 1000, 2),
							]);
							return $this->rawCursor($bufStart + $tagEnd + 1);
						}
					}
					$i = $tagEnd + 1;
					continue;
				}
				$name = $this->tagToken(substr($buf, $lt, $tagEnd - $lt + 1));
				$isSelfClose = $tagEnd > 0 && $buf[$tagEnd - 1] === '/';
				$cnt = count($stack);
				// матчинг пути листа по суффиксу стека (как в seekNextItem)
				if ($name !== '' && $name === $leaf
					&& $cnt >= $need
					&& ($need === 0 || !array_diff_assoc($parents, array_slice($stack, -$need)))
				) {
					// элемент листа начался (самозакрытый — сразу конец)
					if ($isSelfClose) {
						$this->dbg('scanItemEnd:self_closed', [
							'from' => $from, 'end' => $bufStart + $tagEnd + 1,
							'chunks' => $__dbgChunks, 'continued' => $__dbgContinued,
							'ms' => round((microtime(true) - $__dbgT0) * 1000, 2),
						]);
						return $this->rawCursor($bufStart + $tagEnd + 1);
					}
					$openCnt = $cnt + 1;
				}
				if (!$isSelfClose) {
					$stack[] = $name;
				}
				$i = $tagEnd + 1;
			}
			// буфер исчерпан (тег не завершен / разметки нет) — докачиваем
			$this->rawBufPos += $i;
		}
	}

	/**
	 * Многобайтовая кодировка файла (UTF-16LE/BE, UTF-32LE/BE) или '' —
	 * однобайтовая/UTF-8. Определяется по BOM, затем по декларации encoding
	 * (UTF-16/UTF-32 без указания endianness — по умолчанию LE). Кеш на процесс.
	 */
	protected function mbEncoding(): string
	{
		if ($this->mbEncCache !== null) {
			return $this->mbEncCache;
		}
		$this->mbEncCache = '';
		$fh = @fopen($this->absPath, 'rb');
		if (!$fh) {
			return '';
		}
		$head = (string)fread($fh, 2048);
		fclose($fh);
		$bom = substr($head, 0, 4);
		if (str_starts_with($bom, "\xFF\xFE\x00\x00")) {
			$this->mbEncCache = 'UTF-32LE';
		} elseif (str_starts_with($bom, "\x00\x00\xFE\xFF")) {
			$this->mbEncCache = 'UTF-32BE';
		} elseif (str_starts_with($bom, "\xFF\xFE")) {
			$this->mbEncCache = 'UTF-16LE';
		} elseif (str_starts_with($bom, "\xFE\xFF")) {
			$this->mbEncCache = 'UTF-16BE';
		} elseif (preg_match('/encoding\s*=\s*["\'](UTF-?(16|32))["\']/i', $head, $m)) {
			$this->mbEncCache = (int)$m[2] === 32 ? 'UTF-32LE' : 'UTF-16LE';
		}
		return $this->mbEncCache;
	}

	/**
	 * Проверка: ASCII-строка $seq (с паддингом кодировки) начинается в $buf с позиции $pos
	 */
	protected function mbSeqAt(string $buf, int $pos, string $seq): bool
	{
		$padLen = strlen($this->mbPadChar('<'));
		$len = strlen($seq) * $padLen;
		if ($pos < 0 || $pos + $len > strlen($buf)) {
			return false;
		}
		for ($k = 0; $k < strlen($seq); $k++) {
			if (substr($buf, $pos + $k * $padLen, $padLen) !== $this->mbPadChar($seq[$k])) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Байтовое представление ASCII-символа в многобайтовой кодировке файла
	 */
	protected function mbPadChar(string $ch): string
	{
		$enc = $this->mbEncoding();
		$be = str_ends_with($enc, 'BE');
		$pad = $enc === 'UTF-32LE' || $enc === 'UTF-32BE' ? "\x00\x00\x00" : "\x00";
		return $be ? $pad.$ch : $ch.$pad;
	}

	/**
	 * Raw-скан конца текущего элемента листа для многобайтовых кодировок
	 * (UTF-16/32): тот же алгоритм, что scanItemEnd, но теги ищутся по
	 * байтовым паттернам с NUL-паддингом (ASCII-теги побайтово предсказуемы).
	 * Используется ТОЛЬКО для оценки размера элемента (лимит гигантских узлов)
	 * — для позиционирования reader байтовый курсор многобайтовых файлов
	 * неприменим.
	 *
	 * @param int $from байтовое смещение, с которого начинать скан
	 * @param array $segments путь листа (последний сегмент — сам элемент)
	 * @return int смещение сразу после закрывающего тега, -1 — не найдено
	 */
	protected function scanItemEndMb(int $from, array $segments): int
	{
		$enc = $this->mbEncoding();
		if ($enc === '' || !is_file($this->absPath) || $from < 0 || $this->mbScanFailed) {
			return -1;
		}
		if ($this->mbFh === null) {
			$this->mbFh = @fopen($this->absPath, 'rb');
			if (!$this->mbFh) {
				$this->mbScanFailed = true;
				return -1;
			}
		}
		if ($from !== $this->mbBufStart + $this->mbBufPos) {
			$this->mbBuf = '';
			$this->mbBufStart = $from;
			$this->mbBufPos = 0;
		}
		$size = (int)@filesize($this->absPath);
		if ($from >= $size) {
			return -1;
		}
		$depth = count($segments);
		$leaf = $segments[$depth - 1];
		$need = $depth - 1;
		$parents = array_slice($segments, 0, $need);
		$stack = $parents;
		$openCnt = 0;
		$lt = $this->mbPadChar('<');
		$padLen = strlen($lt);
		$isBe = str_ends_with($enc, 'BE');
		// символ padding-байта в имени/границе: для LE паддинг после символа,
		// для BE — перед; ASCII-байты символов идут с шагом padLen
		$charAt = function (string $buf, int $pos) use ($isBe, $padLen): string {
			return $isBe ? $buf[$pos + $padLen - 1] : $buf[$pos];
		};
		$needMore = false;
		while (true) {
			if ($this->mbBufPos > 0) {
				$this->mbBuf = substr($this->mbBuf, $this->mbBufPos);
				$this->mbBufStart += $this->mbBufPos;
				$this->mbBufPos = 0;
			}
			if ($this->mbBuf === '' || $needMore) {
				if (ftell($this->mbFh) !== $this->mbBufStart) {
					fseek($this->mbFh, $this->mbBufStart);
				}
				$chunk = fread($this->mbFh, 131072);
				if ($chunk === false || $chunk === '') {
					$this->mbScanFailed = true;
					return -1;
				}
				$this->mbBuf .= $chunk;
				$needMore = false;
			}
			$buf = (string)substr($this->mbBuf, $this->mbBufPos);
			$bufStart = $this->mbBufStart + $this->mbBufPos;
			$bufLen = strlen($buf);
			$i = 0;
			while ($i < $bufLen) {
				$ltPos = strpos($buf, $lt, $i);
				if ($ltPos === false) {
					$i = $bufLen;
					break;
				}
				$i = $ltPos + $padLen;
				// EOF внутри кандидата-тега — докачиваем
				if ($i + $padLen > $bufLen) {
					$i = $ltPos;
					$needMore = true;
					break;
				}
				$isClose = false;
				if ($charAt($buf, $i) === '/') {
					$isClose = true;
					$i += $padLen;
				} elseif ($charAt($buf, $i) === '!') {
					// CDATA / комментарий / DOCTYPE / PI — пропускаем целиком
					$isCdata = $this->mbSeqAt($buf, $ltPos, '<![CDATA[');
					if ($isCdata) {
						// ищем ']]>' (три пад-символа подряд)
						$brPos = strpos($buf, $this->mbPadChar(']'), $i);
						$found = false;
						while ($brPos !== false) {
							if ($this->mbSeqAt($buf, $brPos, ']]>')) {
								$seqLen = 3 * $padLen;
								if ($brPos + $seqLen > $bufLen) {
									// хвост ']]>' в следующем чанке
									$i = $brPos;
									$needMore = true;
									break 2;
								}
								$i = $brPos + $seqLen;
								$found = true;
								break;
							}
							$brPos = strpos($buf, $this->mbPadChar(']'), $brPos + $padLen);
						}
						if (!$found) {
							$i = $ltPos;
							$needMore = true;
							break;
						}
						continue;
					}
					// комментарий/DOCTYPE/PI — до ближайшего '>'
					$gt = strpos($buf, $this->mbPadChar('>'), $i);
					if ($gt === false) {
						$i = $ltPos;
						$needMore = true;
						break;
					}
					$i = $gt + $padLen;
					continue;
				}
				// читаем имя тега: ASCII-символы имени с паддингом
				$name = '';
				while (true) {
					if ($i + $padLen > $bufLen) {
						$i = $ltPos;
						$needMore = true;
						break 2;
					}
					$c = $charAt($buf, $i);
					if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n" || $c === '>' || $c === '/') {
						break;
					}
					if (!preg_match('/[A-Za-z0-9_\:\.\-]/', $c)) {
						// не тег (мусорный '<' в тексте) — сдвиг и поиск следующего
						break;
					}
					$name .= $c;
					$i += $padLen;
				}
				if ($name === '') {
					continue;
				}
				// самозакрытый: '/' перед '>' — проверяем хвост тега
				$isSelfClose = false;
				if ($charAt($buf, $i) === '/') {
					// возможно самозакрытие, а возможно '/имя' в тексте; считаем
					// самозакрытым только если дальше следует '>'
					if ($i + 2 * $padLen <= $bufLen && substr($buf, $i + $padLen, $padLen) === $this->mbPadChar('>')) {
						$isSelfClose = true;
					}
				}
				if ($isClose) {
					$lname = mb_strtolower($name);
					// снимаем элемент со стека (как в scanItemEnd: поиск имени
					// по стеку, а не только leaf — иначе стек не падает и
					// глубина элемента листа не детектируется)
					for ($k = count($stack) - 1; $k >= 0; $k--) {
						if ($stack[$k] === $lname) {
							$stack = array_slice($stack, 0, $k);
							break;
						}
					}
					if ($openCnt > 0 && count($stack) < $openCnt) {
						$end = $bufStart + $i + $padLen; // после закрывающего '>'
						$this->mbBufPos = max(0, $end - $this->mbBufStart);
						return $end;
					}
					continue;
				}
				$cnt = count($stack);
				if (mb_strtolower($name) === $leaf
					&& $cnt >= $need
					&& ($need === 0 || !array_diff_assoc($parents, array_slice($stack, -$need)))
				) {
					if ($isSelfClose) {
						$end = $bufStart + $i + 2 * $padLen; // после '/>'
						$this->mbBufPos = max(0, $end - $this->mbBufStart);
						return $end;
					}
					$openCnt = $cnt + 1;
				}
				if (!$isSelfClose) {
					$stack[] = mb_strtolower($name);
				}
			}
			$this->mbBufPos += $i;
		}
	}

	/**
	 * Успешное завершение скана: курсор лексера переносится на новую позицию
	 * (необработанный хвост буфера сохраняется — следующий вызов продолжится
	 * без чтения файла)
	 */
	protected function rawCursor(int $end): int
	{
		$skip = $end - $this->rawBufStart;
		$this->rawBufPos = max(0, $skip);
		return $end;
	}/**
	 * Имя тега из строки '<name ...' / '</name ...' (без namespace-префикса —
	 * как localName в XMLReader).
	 */
	protected function tagToken(string $tag): string
	{
		$len = strlen($tag);
		$i = 1;
		if ($i < $len && $tag[$i] === '/') $i++;
		$start = $i;
		while ($i < $len) {
			$c = $tag[$i];
			if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n" || $c === '>' || $c === '/') {
				break;
			}
			$i++;
		}
		$name = substr($tag, $start, $i - $start);
		// namespace-префикс ('c:offer' -> 'offer') — XMLReader матчит по localName
		$colon = strrpos($name, ':');
		if ($colon !== false) {
			$name = substr($name, $colon + 1);
		}
		return strtolower($name);
	}

	/**
	 * Поиск закрывающего '>' тега с учетом кавычек в атрибутах
	 * (<category name="a>b">). Возвращает индекс '>' или -1 (тег не завершен).
	 *
	 * Возобновляемый скан: $scanFrom/$quoteState (по ссылке) сохраняют позицию
	 * и состояние кавычки между вызовами — при докачке чанка новый strpos
	 * идет с места остановки, а не с начала тега (иначе гигантский незакрытый
	 * тег копится в буфере и повторный скан каждого чанка дает O(n²) —
	 * fatal по max_execution_time).
	 */
	protected function findTagEnd(string $buf, int $lt, int $bufLen, int &$scanFrom = -1, string &$quoteState = ''): int
	{
		$i = ($scanFrom > $lt) ? $scanFrom : $lt + 1;
		$quote = $quoteState;
		while ($i < $bufLen) {
			$cand = $bufLen;
			if ($quote === '') {
				$gt = strpos($buf, '>', $i);
				if ($gt !== false && $gt < $cand) { $cand = $gt; }
				$q1 = strpos($buf, '"', $i);
				if ($q1 !== false && $q1 < $cand) { $cand = $q1; $quote = '"'; }
				$q2 = strpos($buf, "'", $i);
				if ($q2 !== false && $q2 < $cand) { $cand = $q2; $quote = "'"; }
				if ($cand === $bufLen) { $scanFrom = $bufLen; $quoteState = $quote; return -1; }
				if ($cand === $gt) { $scanFrom = -1; $quoteState = ''; return $cand; }
			} else {
				$q = strpos($buf, $quote, $i);
				if ($q === false) { $scanFrom = $bufLen; $quoteState = $quote; return -1; }
				$cand = $q;
				$quote = '';
			}
			$i = $cand + 1;
		}
		$scanFrom = $bufLen;
		$quoteState = $quote;
		return -1;
	}

	/**
	 * Открытие reader-потока с заданной байтовой позиции файла:
	 * URI 'awzseek://<offset>|<path>|<parents>' — stream-wrapper 'awzseek'
	 * проксирует файл с fseek на offset и оборачивает фрагмент в виртуальные
	 * предки (parents) — иначе повторяющиеся элементы листа для libxml
	 * выглядят как несколько корней документа («Extra content» — fatal).
	 * Курсор корректен для однобайтовых кодировок: raw-смещения совпадают с позициями
	 * в XMLReader-потоке.
	 *
	 * @param int $offset байтовое смещение стартового тега элемента
	 * @param array $segments путь листа (последний сегмент — сам элемент)
	 */
	protected function openStreamAt(int $offset, array $segments = [])
	{
		if (!is_file($this->absPath) || $offset < 0) {
			return null;
		}
		self::registerSeekStream();
		$parents = array_slice($segments, 0, count($segments) - 1);
		$parentsUri = '';
		foreach ($parents as $parent) {
			$parentsUri .= '|' . rawurlencode((string)$parent);
		}
		// не-UTF-8 файл: кодировка передается в поток (виртуальный header
		// дополняется декларацией) — без нее libxml декодирует cp1251-поток
		// как UTF-8, парсер падает на первой кириллической букве и курсор
		// сбрасывался: каждый хит проматывал файл с самого начала
		$encUri = '';
		$enc = $this->detectEncoding();
		if ($enc !== '' && !in_array(strtoupper($enc), ['UTF-8', 'UTF8'], true)) {
			$encUri = '|enc:' . rawurlencode($enc);
		}
		$reader = new \XMLReader();
		if (!$reader->open('awzseek://' . $offset . '|' . str_replace('\\', '/', $this->absPath) . $parentsUri . $encUri, null, LIBXML_NOWARNING | LIBXML_NOERROR)) {
			$this->dbg('openStreamAt:failed', [
				'offset' => $offset,
				'uri' => mb_substr('awzseek://' . $offset . '|' . str_replace('\\', '/', $this->absPath) . $parentsUri . $encUri, 0, 300),
			]);
			return null;
		}
		$this->dbg('openStreamAt:ok', ['offset' => $offset, 'parents' => count($parents), 'enc' => $enc]);
		$this->elemStack = [];
		$this->readerEof = false;
		return $reader;
	}

	/**
	 * Кодировка файла из декларации <?xml encoding="..."?> (первый Кб).
	 * Пусто — декларации нет (по умолчанию UTF-8).
	 */
	protected function detectEncoding(): string
	{
		$fh = @fopen($this->absPath, 'rb');
		if (!$fh) {
			return '';
		}
		$head = (string)fread($fh, 1024);
		fclose($fh);
		if (preg_match('/encoding\s*=\s*["\']([^"\']+)["\']/i', $head, $m)) {
			return trim($m[1]);
		}
		return '';
	}

	/**
	 * Регистрация stream-wrapper 'awzseek' (один раз).
	 */
	protected static function registerSeekStream(): void
	{
		if (!in_array('awzseek', stream_get_wrappers(), true)) {
			stream_wrapper_register('awzseek', FastXmlReaderSeekStream::class);
		}
	}
}

/**
 * Stream-wrapper 'awzseek': прокси к файлу с fseek на заданное байтовое
 * смещение. URI: awzseek://<offset>|<path>|<parent1>|<parent2>...
 * Фрагмент файла с середины не является валидным XML документом
 * (повторяющиеся элементы листа выглядят для libxml как несколько корней —
 * fatal «Extra content at the end of document»). Поэтому поток оборачивается
 * в виртуальных предков элемента листа: header открывает родительские теги
 * (<shop><offers>...). Закрывающие теги предков в данных файла уже есть
 * (читаем до EOF) — footer не нужен, дублирование close-тегов ломает libxml.
 */
class FastXmlReaderSeekStream
{
	/** @var resource|null */
	public $context;

	/** @var resource|null */
	private $fh = null;

	/** @var string открывающие теги виртуальных предков (header) */
	private string $header = '';

	/** @var int сколько байт header уже отдано */
	private int $hpos = 0;

	/** @var int смещение в файле (для url_stat) */
	private int $offset = 0;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
	{
		// awzseek://<offset>|<path>|<parent1>|<parent2>...
		$uri = substr($path, strlen('awzseek://'));
		$pos = strpos($uri, '|');
		if ($pos === false) {
			return false;
		}
		$offset = (int)substr($uri, 0, $pos);
		$rest = substr($uri, $pos + 1);
		$parents = [];
		// последний сегмент '|' в URI отсутствует: путь файла не содержит '|',
		// родители кодируются rawurlencode — декодируем все сегменты после пути
		$parts = explode('|', $rest);
		$basePath = array_shift($parts);
		$encoding = '';
		foreach ($parts as $part) {
			$name = rawurldecode($part);
			// сегмент 'enc:<кодировка>' — декларация кодировки для header
			if (str_starts_with($part, 'enc:')) {
				$encoding = rawurldecode(substr($part, 4));
				continue;
			}
			if ($name !== '') {
				$parents[] = $name;
			}
		}
		if (!is_file($basePath)) {
			return false;
		}
		$fh = fopen($basePath, 'rb');
		if (!$fh) {
			return false;
		}
		if ($offset > 0) {
			fseek($fh, $offset);
		}
		$opens = '';
		// не-UTF-8 файл: декларация кодировки в виртуальном header —
		// libxml корректно декодирует поток с середины файла
		if ($encoding !== '') {
			$opens .= '<?xml version="1.0" encoding="' . htmlspecialchars($encoding, ENT_QUOTES) . '"?>';
		}
		foreach ($parents as $parent) {
			$opens .= '<' . $parent . '>';
		}
		$this->header = $opens;
		$this->offset = $offset;
		$this->hpos = 0;
		$this->fh = $fh;
		return true;
	}

	public function stream_read(int $count): string
	{
		if ($this->fh === null) {
			return '';
		}
		if ($this->hpos < strlen($this->header)) {
			$s = substr($this->header, $this->hpos, $count);
			$this->hpos += strlen($s);
			return $s;
		}
		return (string)fread($this->fh, $count);
	}

	public function stream_eof(): bool
	{
		if ($this->fh === null) {
			return true;
		}
		if ($this->hpos < strlen($this->header)) {
			return false;
		}
		return feof($this->fh);
	}

	public function stream_close(): void
	{
		if ($this->fh !== null) {
			fclose($this->fh);
			$this->fh = null;
		}
	}

	/**
	 * XMLReader требует url_stat для URI источника —
	 * возвращаем stat целевого файла (размер с вычетом смещения).
	 */
	public function url_stat(string $path, int $flags): array|false
	{
		$uri = substr($path, strlen('awzseek://'));
		$pos = strpos($uri, '|');
		if ($pos === false) {
			return false;
		}
		$offset = (int)substr($uri, 0, $pos);
		$rest = substr($uri, $pos + 1);
		$basePath = explode('|', $rest)[0];
		if (!is_file($basePath)) {
			return false;
		}
		$st = @stat($basePath);
		if ($st === false) {
			return false;
		}
		if ($offset > 0) {
			$st['size'] = max(0, (int)$st['size'] - $offset);
		}
		return $st;
	}

	public function stream_stat(): array|false
	{
		if ($this->fh === null) {
			return false;
		}
		return @fstat($this->fh) ?: false;
	}
}