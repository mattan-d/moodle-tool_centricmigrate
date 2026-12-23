<?php
// Copyright © CentricApp LTD. dev@centricapp.co.il

namespace tool_centricmigrate\local;

defined('MOODLE_INTERNAL') || die();

use tool_centricmigrate\package;
use tool_centricmigrate\xml;

/**
 * Reads user data and assignment submissions from the course backups inside a Workplace package.
 *
 * Only moodle_backup.xml and activities/assign_* /assign.xml are extracted, so large backups stay cheap.
 */
class backup_inspector {

    /** @var package */
    protected $package;

    /**
     * @param package $package
     */
    public function __construct(package $package) {
        $this->package = $package;
    }

    /**
     * Content hash of the course backup.mbz, or null when the record has none.
     *
     * @param array $data Parsed data/course/N.xml
     * @return string|null
     */
    public static function backup_hash(array $data): ?string {
        foreach (xml::files($data) as $file) {
            $filename = (string)xml::value($file['filename'] ?? '');
            $filearea = (string)xml::value($file['filearea'] ?? '');
            if ($filename === 'backup.mbz' || $filearea === 'coursebackup') {
                $hash = (string)xml::value($file['contenthash'] ?? '');
                if ($hash !== '') {
                    return $hash;
                }
            }
        }
        return null;
    }

    /**
     * Every course in the package with its assignments and submission counts.
     *
     * @return array{courses:array,totals:array{courses:int,withuserdata:int,assignments:int,submissions:int}}
     */
    public function inspect_package(): array {
        $courses = [];
        $totals = ['courses' => 0, 'withuserdata' => 0, 'assignments' => 0, 'submissions' => 0];
        foreach ($this->package->iterate_entities('course') as $oldid => $data) {
            $info = $this->inspect_course($data);
            $info['oldid'] = (int)$oldid;
            $info['fullname'] = (string)xml::value($data['fullname'] ?? '');
            $info['shortname'] = (string)xml::value($data['shortname'] ?? '');
            $courses[] = $info;
            $totals['courses']++;
            if ($info['userdata']) {
                $totals['withuserdata']++;
            }
            $totals['assignments'] += count($info['assignments']);
            $totals['submissions'] += $info['submissions'];
        }
        return ['courses' => $courses, 'totals' => $totals];
    }

    /**
     * @param array $data Parsed data/course/N.xml
     * @return array{hasbackup:bool,userdata:bool,assignments:array,submissions:int}
     */
    public function inspect_course(array $data): array {
        $empty = ['hasbackup' => false, 'userdata' => false, 'assignments' => [], 'submissions' => 0];
        $hash = self::backup_hash($data);
        if (!$hash || !$this->package->has_content($hash)) {
            return $empty;
        }
        $cachefile = make_temp_directory('centricmigrate/inspect') . '/' . $hash . '.json';
        if (is_readable($cachefile)) {
            $cached = json_decode((string)file_get_contents($cachefile), true);
            if (is_array($cached) && isset($cached['assignments'])) {
                return $cached;
            }
        }

        $mbz = $this->package->extract_content($hash);
        try {
            $info = $this->inspect_mbz($mbz);
        } catch (\Throwable $e) {
            debugging('tool_centricmigrate backup inspect: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return ['hasbackup' => true] + $empty;
        } finally {
            @unlink($mbz);
        }
        file_put_contents($cachefile, json_encode($info));
        return $info;
    }

    /**
     * @param string $mbz Absolute path to a course backup
     * @return array{hasbackup:bool,userdata:bool,assignments:array,submissions:int}
     */
    public function inspect_mbz(string $mbz): array {
        $packer = get_file_packer('application/vnd.moodle.backup');
        $wanted = [];
        foreach ((array)$packer->list_files($mbz) as $entry) {
            $path = ltrim((string)$entry->pathname, './');
            if ($path === 'moodle_backup.xml' || preg_match('#^activities/assign_\d+/assign\.xml$#', $path)) {
                $wanted[] = $path;
            }
        }

        $tempdir = make_request_directory();
        if ($wanted) {
            $packer->extract_to_pathname($mbz, $tempdir, $wanted);
        }

        $info = [
            'hasbackup' => true,
            'userdata' => self::backup_has_userdata($tempdir . '/moodle_backup.xml'),
            'assignments' => [],
            'submissions' => 0,
        ];
        foreach (glob($tempdir . '/activities/assign_*/assign.xml') ?: [] as $file) {
            $assignment = self::read_assignment($file);
            if ($assignment === null) {
                continue;
            }
            $info['assignments'][] = $assignment;
            $info['submissions'] += $assignment['submissions'];
        }
        usort($info['assignments'], static function (array $a, array $b): int {
            return $a['moduleid'] <=> $b['moduleid'];
        });
        return $info;
    }

    /**
     * Whether the backup was made with user data ("users" root setting).
     *
     * @param string $file
     * @return bool
     */
    public static function backup_has_userdata(string $file): bool {
        $root = self::load($file);
        if ($root === null) {
            return false;
        }
        foreach ($root->xpath('//information/settings/setting') ?: [] as $setting) {
            if ((string)$setting->level === 'root' && (string)$setting->name === 'users') {
                return (int)$setting->value === 1;
            }
        }
        return false;
    }

    /**
     * Name and submission counts of one backed-up assignment.
     *
     * A submission counts when it is the latest attempt of a user or group and its status is "submitted".
     *
     * @param string $file activities/assign_N/assign.xml
     * @return array{moduleid:int,name:string,submissions:int,drafts:int}|null
     */
    public static function read_assignment(string $file): ?array {
        $root = self::load($file);
        if ($root === null || !isset($root->assign)) {
            return null;
        }
        $submitted = 0;
        $drafts = 0;
        foreach ($root->xpath('//assign/submissions/submission') ?: [] as $submission) {
            if (isset($submission->latest) && (int)$submission->latest !== 1) {
                continue;
            }
            $status = (string)$submission->status;
            if ($status === 'submitted') {
                $submitted++;
            } else if ($status === 'draft') {
                $drafts++;
            }
        }
        return [
            'moduleid' => (int)($root['moduleid'] ?? 0),
            'name' => trim((string)$root->assign->name),
            'submissions' => $submitted,
            'drafts' => $drafts,
        ];
    }

    /**
     * @param string $file
     * @return \SimpleXMLElement|null
     */
    protected static function load(string $file): ?\SimpleXMLElement {
        if (!is_readable($file)) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        $root = simplexml_load_file($file, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $root === false ? null : $root;
    }
}
