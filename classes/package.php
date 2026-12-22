<?php
// Copyright © CentricApp LTD. dev@centricapp.co.il

namespace tool_centricmigrate;

defined('MOODLE_INTERNAL') || die();

/**
 * Moodle Workplace export package reader.
 */
class package implements \IteratorAggregate {

    public const FORMAT_ZIP = 'zip';
    public const FORMAT_CSV = 'csv';

    /** Moodle user-table columns accepted from a user CSV. */
    public const CSV_USER_FIELDS = [
        'username', 'password', 'email', 'firstname', 'lastname', 'idnumber',
        'institution', 'department', 'phone1', 'phone2', 'city', 'country',
        'address', 'lang', 'timezone', 'auth', 'suspended', 'confirmed',
        'middlename', 'alternatename', 'firstnamephonetic', 'lastnamephonetic',
        'description', 'maildisplay', 'mailformat', 'maildigest', 'autosubscribe',
        'trackforums', 'emailstop', 'calendartype',
    ];

    /** @var string */
    protected $filepath;

    /** @var \ZipArchive|null */
    protected $zip = null;

    /** @var string */
    protected $format = self::FORMAT_ZIP;

    /** @var array|null */
    protected $manifest = null;

    /** @var array */
    protected $index = [];

    /** @var array entity => oldid => record */
    protected $csvrecords = [];

    /** @var string users|categories */
    protected $csvkind = '';

    /** @var array|null olduserid => display name from cohort_members */
    protected $memberfullnames = null;

    /**
     * @param string $filepath Absolute path to a Workplace zip or user CSV.
     */
    public function __construct(string $filepath) {
        $this->filepath = $filepath;
        if (!is_readable($filepath)) {
            throw new \moodle_exception('error:unzip', 'tool_centricmigrate');
        }
        if (self::file_is_zip($filepath)) {
            $this->format = self::FORMAT_ZIP;
            $this->zip = new \ZipArchive();
            if ($this->zip->open($filepath) !== true) {
                throw new \moodle_exception('error:unzip', 'tool_centricmigrate');
            }
            $this->build_index();
            return;
        }
        $this->format = self::FORMAT_CSV;
        $this->load_csv();
    }

    public function __destruct() {
        $this->close();
    }

    /**
     * Close the zip handle.
     */
    public function close(): void {
        if ($this->zip instanceof \ZipArchive) {
            @$this->zip->close();
            $this->zip = null;
        }
    }

    /**
     * @return string zip|csv
     */
    public function get_format(): string {
        return $this->format;
    }

    /**
     * @return bool
     */
    public function is_csv(): bool {
        return $this->format === self::FORMAT_CSV;
    }

    /**
     * @return \ArrayIterator
     */
    public function getIterator(): \Traversable {
        return new \ArrayIterator($this->index);
    }

    /**
     * @return array
     */
    public function get_manifest(): array {
        if ($this->manifest !== null) {
            return $this->manifest;
        }
        if ($this->format === self::FORMAT_CSV) {
            $this->manifest = [
                'exporter' => $this->csvkind === 'categories' ? 'csv_categories' : 'csv_users',
                'wwwroot' => '',
                'siteidentifier' => 'csv:' . substr(sha1_file($this->filepath), 0, 32),
                'release' => '',
                'createdbyname' => '',
            ];
            return $this->manifest;
        }
        $raw = $this->read('workplace.xml');
        if ($raw === null) {
            throw new \moodle_exception('invalidpackage', 'tool_centricmigrate');
        }
        $this->manifest = xml::to_array($raw);
        if (empty($this->manifest)) {
            throw new \moodle_exception('invalidpackage', 'tool_centricmigrate');
        }
        return $this->manifest;
    }

    /**
     * @return string
     */
    public function get_siteidentifier(): string {
        return (string)($this->get_manifest()['siteidentifier'] ?? '');
    }

    /**
     * @return string
     */
    public function get_exporter(): string {
        return (string)($this->get_manifest()['exporter'] ?? '');
    }

    /**
     * Entity type names present under data/.
     *
     * @return string[]
     */
    public function get_entity_types(): array {
        return array_keys($this->index['data'] ?? []);
    }

    /**
     * Paths for an entity type, keyed by original id.
     *
     * @param string $entity
     * @param string $section data or mappings
     * @return string[] oldid => zip path
     */
    public function get_entity_files(string $entity, string $section = 'data'): array {
        return $this->index[$section][$entity] ?? [];
    }

    /**
     * @param string $entity
     * @param string $section
     * @return int
     */
    public function count_entities(string $entity, string $section = 'data'): int {
        return count($this->get_entity_files($entity, $section));
    }

    /**
     * Parsed XML document for one exported record.
     *
     * @param string $entity
     * @param int $oldid
     * @param string $section
     * @return array|null
     */
    public function read_entity(string $entity, int $oldid, string $section = 'data'): ?array {
        if ($this->format === self::FORMAT_CSV) {
            $record = $this->csvrecords[$section][$entity][$oldid] ?? null;
            return $record;
        }
        $files = $this->get_entity_files($entity, $section);
        if (empty($files[$oldid])) {
            return null;
        }
        $raw = $this->read($files[$oldid]);
        if ($raw === null) {
            return null;
        }
        $parsed = xml::to_array($raw);
        $parsed['_oldid'] = $oldid;
        return $parsed;
    }

    /**
     * Iterate parsed records for an entity type.
     *
     * @param string $entity
     * @param string $section
     * @return \Generator
     */
    public function iterate_entities(string $entity, string $section = 'data'): \Generator {
        foreach ($this->get_entity_files($entity, $section) as $oldid => $path) {
            $record = $this->read_entity($entity, (int)$oldid, $section);
            if ($record !== null) {
                yield (int)$oldid => $record;
            }
        }
    }

    /**
     * Read a file from the zip as a string.
     *
     * @param string $path
     * @return string|null
     */
    public function read(string $path): ?string {
        if (!$this->zip instanceof \ZipArchive) {
            return null;
        }
        $contents = $this->zip->getFromName($path);
        if ($contents === false) {
            return null;
        }
        return $contents;
    }

    /**
     * Workplace file-pool path inside the zip (Moodle filedir layout).
     *
     * @param string $contenthash
     * @return string
     */
    public function content_zip_path(string $contenthash): string {
        return 'files/' . substr($contenthash, 0, 2) . '/' . substr($contenthash, 2, 2) . '/' . $contenthash;
    }

    /**
     * Whether the zip contains a hashed content blob.
     *
     * @param string $contenthash
     * @return bool
     */
    public function has_content(string $contenthash): bool {
        if ($contenthash === '' || !$this->zip instanceof \ZipArchive) {
            return false;
        }
        return $this->zip->locateName($this->content_zip_path($contenthash)) !== false;
    }

    /**
     * Extract a hashed content file to a temp path.
     *
     * @param string $contenthash
     * @return string Absolute path
     */
    public function extract_content(string $contenthash): string {
        $dir = make_temp_directory('centricmigrate/files');
        $target = $dir . '/' . $contenthash;
        if (file_exists($target) && filesize($target) > 0) {
            return $target;
        }
        $this->extract_content_to($contenthash, $target);
        return $target;
    }

    /**
     * Extract a hashed content file to an explicit destination path.
     *
     * @param string $contenthash
     * @param string $target Absolute path
     */
    public function extract_content_to(string $contenthash, string $target): void {
        $stream = $this->zip->getStream($this->content_zip_path($contenthash));
        if ($stream === false) {
            throw new \moodle_exception('error:unzip', 'tool_centricmigrate');
        }
        $dir = dirname($target);
        if (!is_dir($dir) && !check_dir_exists($dir, true, true)) {
            fclose($stream);
            throw new \moodle_exception('error:unzip', 'tool_centricmigrate');
        }
        $out = fopen($target, 'wb');
        if ($out === false) {
            fclose($stream);
            throw new \moodle_exception('error:unzip', 'tool_centricmigrate');
        }
        stream_copy_to_stream($stream, $out);
        fclose($out);
        fclose($stream);
    }

    /**
     * Queue of users to import: full records first, then mapping-only stubs
     * (system-cohorts exports have mappings/user but no data/user).
     *
     * @return array[] each ['id' => int, 'section' => 'data'|'mappings']
     */
    public function get_user_import_queue(): array {
        $queue = [];
        $datafiles = $this->get_entity_files('user');
        foreach ($datafiles as $id => $unused) {
            $queue[] = ['id' => (int)$id, 'section' => 'data'];
        }
        foreach ($this->get_entity_files('user', 'mappings') as $id => $unused) {
            if (!isset($datafiles[$id])) {
                $queue[] = ['id' => (int)$id, 'section' => 'mappings'];
            }
        }
        return $queue;
    }

    /**
     * Display name for a mapped user, taken from cohort_members.userfullname.
     *
     * @param int $olduserid
     * @return string
     */
    public function get_user_fullname(int $olduserid): string {
        $names = $this->member_user_fullnames();
        return $names[$olduserid] ?? '';
    }

    /**
     * Split a display name into firstname / lastname.
     *
     * @param string $fullname
     * @return string[] [firstname, lastname]
     */
    public static function split_fullname(string $fullname): array {
        $fullname = trim(preg_replace('/\s+/u', ' ', $fullname) ?? '');
        if ($fullname === '') {
            return ['', ''];
        }
        $parts = explode(' ', $fullname, 2);
        $first = $parts[0];
        $last = $parts[1] ?? $parts[0];
        return [$first, $last];
    }

    /**
     * Human-readable exporter label for preview.
     *
     * @return string
     */
    public function get_exporter_label(): string {
        $exporter = $this->get_exporter();
        $known = [
            'csv_users' => 'csvusers',
            'csv_categories' => 'csvcategories',
            'tool_wp\\tool_wp\\exporter\\cohorts' => 'exportercohorts',
            'tool_wp\\tool_wp\\exporter\\users' => 'exporterusers',
            'tool_wp\\tool_wp\\exporter\\courses' => 'exportercourses',
            'tool_wp\\tool_wp\\exporter\\programs' => 'exporterprograms',
        ];
        if (isset($known[$exporter]) && get_string_manager()->string_exists($known[$exporter], 'tool_centricmigrate')) {
            return get_string($known[$exporter], 'tool_centricmigrate');
        }
        return $exporter;
    }

    /**
     * @return array
     */
    public function summarize(): array {
        return [
            'siteidentifier' => $this->get_siteidentifier(),
            'exporter' => $this->get_exporter(),
            'exporterlabel' => $this->get_exporter_label(),
            'wwwroot' => (string)($this->get_manifest()['wwwroot'] ?? ''),
            'release' => (string)($this->get_manifest()['release'] ?? ''),
            'createdbyname' => (string)($this->get_manifest()['createdbyname'] ?? ''),
            'users' => $this->count_entities('user'),
            'cohorts' => $this->count_entities('cohort'),
            'cohortmembers' => $this->count_entities('cohort_members'),
            'courses' => $this->count_entities('course'),
            'programs' => $this->count_entities('tool_program'),
            'programusers' => $this->count_entities('tool_program_users'),
            'dynamicrules' => $this->count_entities('tool_dynamicrule'),
            'usermappings' => $this->count_entities('user', 'mappings'),
            'cohortmappings' => $this->count_entities('cohort', 'mappings'),
            'categories' => $this->count_entities('coursecategory'),
            'format' => $this->format,
            'csvkind' => $this->csvkind,
        ];
    }

    /**
     * @return array olduserid => fullname
     */
    protected function member_user_fullnames(): array {
        if ($this->memberfullnames !== null) {
            return $this->memberfullnames;
        }
        $this->memberfullnames = [];
        foreach ($this->iterate_entities('cohort_members') as $data) {
            $userid = xml::int($data['userid'] ?? 0);
            $name = trim((string)xml::value($data['userfullname'] ?? ''));
            if ($userid > 0 && $name !== '' && !isset($this->memberfullnames[$userid])) {
                $this->memberfullnames[$userid] = $name;
            }
        }
        return $this->memberfullnames;
    }

    /**
     * Whether the file starts with a ZIP local-file header.
     *
     * @param string $filepath
     * @return bool
     */
    public static function file_is_zip(string $filepath): bool {
        $handle = fopen($filepath, 'rb');
        if ($handle === false) {
            return false;
        }
        $magic = fread($handle, 4);
        fclose($handle);
        return is_string($magic) && str_starts_with($magic, 'PK');
    }

    /**
     * Load a user CSV or a course-category report CSV.
     */
    protected function load_csv(): void {
        $handle = fopen($this->filepath, 'rb');
        if ($handle === false) {
            throw new \moodle_exception('error:invalidcsv', 'tool_centricmigrate');
        }

        $first = fgets($handle);
        if ($first === false) {
            fclose($handle);
            throw new \moodle_exception('error:invalidcsv', 'tool_centricmigrate');
        }
        if (str_starts_with($first, "\xEF\xBB\xBF")) {
            $first = substr($first, 3);
        }
        $delimiter = self::detect_csv_delimiter($first);
        $header = str_getcsv($first, $delimiter);
        $header = array_map([self::class, 'normalize_csv_header'], $header);

        if (in_array('username', $header, true)) {
            $this->load_user_csv_rows($handle, $delimiter, $header);
            return;
        }
        if (in_array('name', $header, true) && (in_array('path', $header, true) || in_array('idnumber', $header, true))) {
            $this->load_category_csv_rows($handle, $delimiter, $header);
            return;
        }

        fclose($handle);
        throw new \moodle_exception('error:invalidcsv', 'tool_centricmigrate');
    }

    /**
     * Map Hebrew/English CSV headers to internal field names.
     *
     * @param mixed $name
     * @return string
     */
    public static function normalize_csv_header($name): string {
        $name = trim((string)$name);
        $lower = \core_text::strtolower($name);
        $map = [
            'username' => 'username',
            'id' => 'id',
            'email' => 'email',
            'firstname' => 'firstname',
            'lastname' => 'lastname',
            'idnumber' => 'idnumber',
            'name' => 'name',
            'path' => 'path',
            'category name' => 'name',
            'category path' => 'path',
            'category idnumber' => 'idnumber',
            'course count' => 'coursecount',
            'שם הקטגוריה' => 'name',
            'נתיב קטגוריה' => 'path',
            'מספר זיהוי של קטגוריה' => 'idnumber',
        ];
        return $map[$lower] ?? $map[$name] ?? $lower;
    }

    /**
     * Split a Moodle category-report path. Separator is " / " so names like UX/UI stay intact.
     *
     * @param string $path
     * @param string $name
     * @return string[]
     */
    public static function split_category_path(string $path, string $name = ''): array {
        $path = trim($path);
        $name = trim($name);
        if ($path === '') {
            return $name === '' ? [] : [$name];
        }
        $parts = preg_split('/\s+\/\s+/u', $path) ?: [];
        $parts = array_values(array_filter(array_map('trim', $parts), static function ($part) {
            return $part !== '';
        }));
        return $parts ?: ($name === '' ? [] : [$name]);
    }

    /**
     * @param resource $handle
     * @param string $delimiter
     * @param array $header
     */
    protected function load_user_csv_rows($handle, string $delimiter, array $header): void {
        $this->csvkind = 'users';
        $this->index = ['data' => ['user' => []], 'mappings' => []];
        $this->csvrecords = ['data' => ['user' => []], 'mappings' => []];
        $linenumber = 1;
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $linenumber++;
            if ($this->csv_row_empty($row)) {
                continue;
            }
            $assoc = $this->csv_row_assoc($header, $row);
            $username = \core_text::strtolower(trim($assoc['username'] ?? ''));
            if ($username === '') {
                continue;
            }
            $assoc['username'] = $username;
            $oldid = (int)($assoc['id'] ?? 0);
            if ($oldid < 1) {
                $oldid = 1000000 + $linenumber;
            }
            if (isset($this->csvrecords['data']['user'][$oldid])) {
                continue;
            }
            $assoc['_oldid'] = $oldid;
            $this->csvrecords['data']['user'][$oldid] = $assoc;
            $this->index['data']['user'][$oldid] = 'csv:user:' . $oldid;
        }
        fclose($handle);

        if (empty($this->index['data']['user'])) {
            throw new \moodle_exception('error:invalidcsv', 'tool_centricmigrate');
        }
        ksort($this->index['data']['user'], SORT_NUMERIC);
    }

    /**
     * @param resource $handle
     * @param string $delimiter
     * @param array $header
     */
    protected function load_category_csv_rows($handle, string $delimiter, array $header): void {
        $this->csvkind = 'categories';
        $this->index = ['data' => ['coursecategory' => []], 'mappings' => []];
        $this->csvrecords = ['data' => ['coursecategory' => []], 'mappings' => []];
        $linenumber = 1;
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $linenumber++;
            if ($this->csv_row_empty($row)) {
                continue;
            }
            $assoc = $this->csv_row_assoc($header, $row);
            $name = trim($assoc['name'] ?? '');
            $path = trim($assoc['path'] ?? '');
            if ($name === '' && $path === '') {
                continue;
            }
            $segments = self::split_category_path($path, $name);
            if ($segments === []) {
                continue;
            }
            if ($name === '') {
                $name = end($segments);
            }
            $oldid = $linenumber;
            $record = [
                'name' => $name,
                'idnumber' => trim($assoc['idnumber'] ?? ''),
                'path' => $path !== '' ? $path : $name,
                'segments' => $segments,
                '_oldid' => $oldid,
            ];
            $this->csvrecords['data']['coursecategory'][$oldid] = $record;
            $this->index['data']['coursecategory'][$oldid] = 'csv:coursecategory:' . $oldid;
        }
        fclose($handle);

        if (empty($this->index['data']['coursecategory'])) {
            throw new \moodle_exception('error:invalidcsv', 'tool_centricmigrate');
        }
        ksort($this->index['data']['coursecategory'], SORT_NUMERIC);
    }

    /**
     * @param array $header
     * @param array $row
     * @return array
     */
    protected function csv_row_assoc(array $header, array $row): array {
        $assoc = [];
        foreach ($header as $i => $name) {
            if ($name === '') {
                continue;
            }
            $assoc[$name] = isset($row[$i]) ? trim((string)$row[$i]) : '';
        }
        return $assoc;
    }

    /**
     * @param string $headerline
     * @return string
     */
    protected static function detect_csv_delimiter(string $headerline): string {
        $counts = [
            ',' => substr_count($headerline, ','),
            ';' => substr_count($headerline, ';'),
            "\t" => substr_count($headerline, "\t"),
        ];
        arsort($counts);
        $delimiter = array_key_first($counts);
        return $counts[$delimiter] > 0 ? $delimiter : ',';
    }

    /**
     * @param array $row
     * @return bool
     */
    protected function csv_row_empty(array $row): bool {
        foreach ($row as $value) {
            if (trim((string)$value) !== '') {
                return false;
            }
        }
        return true;
    }

    /**
     * Index zip entries by section/entity/id.
     */
    protected function build_index(): void {
        $this->index = ['data' => [], 'mappings' => []];
        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            $name = $this->zip->getNameIndex($i);
            if (!preg_match('#^(data|mappings)/([^/]+)/(\d+)\.xml$#', $name, $matches)) {
                continue;
            }
            $this->index[$matches[1]][$matches[2]][(int)$matches[3]] = $name;
        }
        foreach (['data', 'mappings'] as $section) {
            foreach ($this->index[$section] as &$files) {
                ksort($files, SORT_NUMERIC);
            }
        }
    }
}
