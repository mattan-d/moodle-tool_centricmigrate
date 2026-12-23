<?php
// Copyright © CentricApp LTD. dev@centricapp.co.il

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/filelib.php');

use tool_centricmigrate\form\confirm_form;
use tool_centricmigrate\form\upload_form;
use tool_centricmigrate\job;
use tool_centricmigrate\local\backup_inspector;
use tool_centricmigrate\local\program_importer;
use tool_centricmigrate\package;
use tool_centricmigrate\processor;

core_php_time_limit::raise(HOURSECS);
raise_memory_limit(MEMORY_HUGE);

$context = context_system::instance();
require_login();
tool_centricmigrate_require_access($context);
tool_centricmigrate_setup_admin_page();

$jobid = optional_param('jobid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHANUMEXT);

$PAGE->set_url(new moodle_url('/admin/tool/centricmigrate/index.php', $jobid ? ['jobid' => $jobid] : []));

if (!tool_centricmigrate_is_ready()) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('uploadheading', 'tool_centricmigrate'));
    echo $OUTPUT->notification(get_string('needsupgrade', 'tool_centricmigrate'), \core\output\notification::NOTIFY_ERROR);
    echo $OUTPUT->single_button(new moodle_url('/admin/index.php'), get_string('notifications', 'admin'), 'get');
    echo $OUTPUT->footer();
    exit;
}

if ($jobid && $action === 'run') {
    require_sesskey();
    \core\session\manager::write_close();
    $job = job::get($jobid);
    require_user_key_match($job);
    $processor = new processor($job);
    $more = $processor->run_batch(false);
    if ($job->get_status() === job::STATUS_ERROR) {
        redirect(new moodle_url('/admin/tool/centricmigrate/index.php', ['jobid' => $jobid, 'action' => 'results']));
    }
    if ($more) {
        $continueurl = new moodle_url('/admin/tool/centricmigrate/index.php', [
            'jobid' => $jobid,
            'action' => 'run',
            'sesskey' => sesskey(),
        ]);
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('processing', 'tool_centricmigrate'));
        echo $OUTPUT->notification($processor->get_progress_label(), \core\output\notification::NOTIFY_INFO);
        echo html_writer::div(get_string('progress', 'tool_centricmigrate'), 'mb-2');
        echo html_writer::link($continueurl, get_string('continueimport', 'tool_centricmigrate'), [
            'id' => 'tool-centricmigrate-continue',
            'class' => 'btn btn-primary',
        ]);
        echo html_writer::script('setTimeout(function() { window.location = ' .
            json_encode($continueurl->out(false)) . '; }, 400);');
        echo $OUTPUT->footer();
        exit;
    }
    redirect(new moodle_url('/admin/tool/centricmigrate/index.php', ['jobid' => $jobid, 'action' => 'results']));
}

if ($jobid && $action === 'results') {
    $job = job::get($jobid);
    require_user_key_match($job);
    echo $OUTPUT->header();
    if ($job->get_status() === job::STATUS_ERROR) {
        echo $OUTPUT->heading(get_string('importerror', 'tool_centricmigrate'));
        echo $OUTPUT->notification($job->get_record()->errormsg ?: get_string('importerror', 'tool_centricmigrate'),
            \core\output\notification::NOTIFY_ERROR);
    } else {
        echo $OUTPUT->heading(get_string('importcomplete', 'tool_centricmigrate'));
    }
    echo render_job_results($job);
    echo $OUTPUT->single_button(new moodle_url('/admin/tool/centricmigrate/index.php'),
        get_string('newimport', 'tool_centricmigrate'), 'get');
    echo $OUTPUT->footer();
    exit;
}

$uploadform = new upload_form();
if ($uploadform->is_cancelled()) {
    redirect(new moodle_url('/admin/tool/centricmigrate/index.php'));
}

if ($uploaddata = $uploadform->get_data()) {
    $tmp = $uploadform->save_temp_file('backupfile');
    if (!$tmp) {
        throw new moodle_exception('invalidpackage', 'tool_centricmigrate');
    }
    try {
        $package = new package($tmp);
        $summary = $package->summarize();
        $package->close();
    } catch (moodle_exception $e) {
        @unlink($tmp);
        throw $e;
    }

    $filename = $uploadform->get_new_filename('backupfile') ?: 'workplace-export.zip';
    if (($summary['format'] ?? '') === package::FORMAT_CSV && !preg_match('/\.csv$/i', $filename)) {
        $filename .= '.csv';
    }
    $job = job::create([
        'filename' => $filename,
        'siteidentifier' => $summary['siteidentifier'] ?: 'unknown',
        'exporter' => $summary['exporter'],
    ]);
    $job->store_package_from_path($tmp, $filename);
    @unlink($tmp);
    redirect(new moodle_url('/admin/tool/centricmigrate/index.php', ['jobid' => $job->get_id()]));
}

if ($jobid) {
    $job = job::get($jobid);
    require_user_key_match($job);
    $package = new package($job->get_package_path());
    $summary = $package->summarize();
    $backups = !empty($summary['courses']) ? (new backup_inspector($package))->inspect_package() : null;
    $package->close();

    $confirmform = new confirm_form(null, ['jobid' => $jobid, 'summary' => $summary, 'backups' => $backups]);
    if ($confirmform->is_cancelled()) {
        redirect(new moodle_url('/admin/tool/centricmigrate/index.php'));
    }
    if ($confirmdata = $confirmform->get_data()) {
        $options = [
            'importusers' => (int)($confirmdata->importusers ?? 0),
            'updateusers' => (int)($confirmdata->updateusers ?? 0),
            'authfallback' => $confirmdata->authfallback ?? 'manual',
            'importcohorts' => (int)($confirmdata->importcohorts ?? 0),
            'importcohortmembers' => (int)($confirmdata->importcohortmembers ?? 0),
            'importcategories' => (int)($confirmdata->importcategories ?? 0),
            'importcourses' => (int)($confirmdata->importcourses ?? 0),
            'coursecategory' => (int)($confirmdata->coursecategory ?? 0),
            'restoreuserdata' => (int)($confirmdata->restoreuserdata ?? 0),
            'importprograms' => (int)($confirmdata->importprograms ?? 0),
            'importprogramusers' => (int)($confirmdata->importprogramusers ?? 0),
            'enrolprogramusers' => (int)($confirmdata->enrolprogramusers ?? 0),
        ];
        $job->set_options($options);
        $job->set_progress(job::STEP_PREVIEW, 0);
        redirect(new moodle_url('/admin/tool/centricmigrate/index.php', [
            'jobid' => $jobid,
            'action' => 'run',
            'sesskey' => sesskey(),
        ]));
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('previewheading', 'tool_centricmigrate'));
    echo render_package_preview($summary, $backups);
    if ($backups) {
        echo render_backup_preview($backups);
    }
    $confirmform->display();
    echo $OUTPUT->footer();
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('uploadheading', 'tool_centricmigrate'));
echo html_writer::div(get_string('uploadintro', 'tool_centricmigrate'), 'mb-3');
echo html_writer::div(get_string('clihelp', 'tool_centricmigrate'), 'alert alert-info');
$uploadform->display();
echo $OUTPUT->footer();

/**
 * Site admins and managers with the import cap may use this tool.
 * Missing capabilities (plugin not upgraded yet) must not lock out site admins.
 *
 * @param context $context
 */
function tool_centricmigrate_require_access(context $context): void {
    if (is_siteadmin() || has_capability('moodle/site:config', $context)) {
        return;
    }
    if (get_capability_info('tool/centricmigrate:import')
            && has_capability('tool/centricmigrate:import', $context)) {
        return;
    }
    throw new moodle_exception('error:capability', 'tool_centricmigrate');
}

/**
 * Register the admin layout. Do not require the page to already exist in the admin tree
 * (Moodle skips settings.php until the plugin is installed/upgraded).
 */
function tool_centricmigrate_setup_admin_page(): void {
    global $PAGE, $SITE;

    try {
        admin_externalpage_setup('tool_centricmigrate');
        return;
    } catch (Throwable $e) {
        // Plugin pending upgrade, or the admin node is not registered yet.
    }

    $PAGE->set_context(context_system::instance());
    $PAGE->set_pagelayout('admin');
    $PAGE->set_title(get_string('pluginname', 'tool_centricmigrate'));
    $PAGE->set_heading($SITE->fullname);
}

/**
 * True when install/upgrade finished and job tables exist.
 *
 * @return bool
 */
function tool_centricmigrate_is_ready(): bool {
    global $DB;

    try {
        $info = core_plugin_manager::instance()->get_plugin_info('tool_centricmigrate');
        if (!$info || !$info->is_installed_and_upgraded()) {
            return false;
        }
        return $DB->get_manager()->table_exists('tool_centricmigrate_job');
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Ensure the current user owns the job (or is an admin).
 *
 * @param job $job
 */
function require_user_key_match(job $job): void {
    global $USER;
    if ((int)$job->get_record()->userid !== (int)$USER->id && !is_siteadmin()) {
        throw new moodle_exception('jobnotfound', 'tool_centricmigrate');
    }
}

/**
 * @param array $summary
 * @param array|null $backups backup_inspector::inspect_package()
 * @return string
 */
function render_package_preview(array $summary, ?array $backups = null): string {
    $iscsv = ($summary['format'] ?? '') === package::FORMAT_CSV;
    $table = new html_table();
    $table->attributes['class'] = 'generaltable tool-centricmigrate-preview';
    $table->data = [];
    if (!$iscsv) {
        $table->data[] = [get_string('sourceinfo', 'tool_centricmigrate'), s($summary['wwwroot'])];
    }
    $table->data[] = [get_string('exporter', 'tool_centricmigrate'), s($summary['exporterlabel'] ?? $summary['exporter'] ?? '')];
    if (!$iscsv) {
        $table->data[] = [get_string('releasedata', 'tool_centricmigrate'), s($summary['release'])];
        $table->data[] = [get_string('createdby', 'tool_centricmigrate'), s($summary['createdbyname'])];
    }
    $table->data[] = [get_string('countusers', 'tool_centricmigrate'), $summary['users']];
    if (!empty($summary['usermappings']) && empty($summary['users'])) {
        $table->data[] = [get_string('countusermappings', 'tool_centricmigrate'), (int)$summary['usermappings']];
    }
    $table->data[] = [get_string('countcategories', 'tool_centricmigrate'), $summary['categories'] ?? 0];
    $table->data[] = [get_string('countcohorts', 'tool_centricmigrate'), $summary['cohorts']];
    $table->data[] = [get_string('countcohortmembers', 'tool_centricmigrate'), $summary['cohortmembers']];
    $table->data[] = [get_string('countcourses', 'tool_centricmigrate'), $summary['courses']];
    if ($backups) {
        $table->data[] = [get_string('countassignments', 'tool_centricmigrate'), (int)$backups['totals']['assignments']];
        $table->data[] = [get_string('countsubmissions', 'tool_centricmigrate'), (int)$backups['totals']['submissions']];
    }
    $table->data[] = [get_string('countprograms', 'tool_centricmigrate'), $summary['programs']];
    $table->data[] = [get_string('countprogramusers', 'tool_centricmigrate'), $summary['programusers']];
    $table->data[] = [
        get_string('countdynamicrules', 'tool_centricmigrate'),
        $summary['dynamicrules']
            ? $summary['dynamicrules'] . ' (' . get_string('skippedunsupported', 'tool_centricmigrate') . ')'
            : 0,
    ];
    $html = html_writer::tag('h3', get_string('contents', 'tool_centricmigrate'));
    $html .= html_writer::table($table);
    if (($summary['programs'] || $summary['programusers']) && !program_importer::is_available()) {
        $html .= html_writer::div(get_string('localprogrammissing', 'tool_centricmigrate'), 'alert alert-warning');
    }
    return $html;
}

/**
 * Assignments and submissions found in each course backup.
 *
 * @param array $backups backup_inspector::inspect_package()
 * @return string
 */
function render_backup_preview(array $backups): string {
    $totals = $backups['totals'];
    $html = html_writer::tag('h3', get_string('backupsubmissions', 'tool_centricmigrate'));
    if (empty($totals['withuserdata'])) {
        $html .= html_writer::div(get_string('backupnouserdata', 'tool_centricmigrate'), 'alert alert-warning');
    } else if ($totals['withuserdata'] < $totals['courses']) {
        $html .= html_writer::div(get_string('backupsomeuserdata', 'tool_centricmigrate', (object)$totals), 'alert alert-info');
    }

    $yes = get_string('yes');
    $no = get_string('no');
    $table = new html_table();
    $table->attributes['class'] = 'generaltable tool-centricmigrate-backups';
    $table->head = [
        get_string('course'),
        get_string('backupuserdata', 'tool_centricmigrate'),
        get_string('assignment', 'tool_centricmigrate'),
        get_string('submissions', 'tool_centricmigrate'),
    ];
    $table->align = ['', '', '', 'center'];
    foreach ($backups['courses'] as $course) {
        $name = html_writer::tag('strong', s($course['fullname'])) .
            html_writer::div(s($course['shortname']), 'text-muted small');
        if (empty($course['hasbackup'])) {
            $table->data[] = [$name, '—', html_writer::span(get_string('backupmissing', 'tool_centricmigrate'), 'text-danger'), ''];
            continue;
        }
        $userdata = $course['userdata'] ? html_writer::span($yes, 'badge bg-success text-white')
            : html_writer::span($no, 'badge bg-secondary text-white');
        if (empty($course['assignments'])) {
            $table->data[] = [$name, $userdata, html_writer::span(get_string('noassignments', 'tool_centricmigrate'), 'text-muted'), ''];
            continue;
        }
        foreach ($course['assignments'] as $index => $assignment) {
            $count = (int)$assignment['submissions'];
            if (!empty($assignment['drafts'])) {
                $count .= html_writer::div(get_string('draftsubmissions', 'tool_centricmigrate', (int)$assignment['drafts']),
                    'text-muted small');
            }
            $table->data[] = [
                $index === 0 ? $name : '',
                $index === 0 ? $userdata : '',
                s($assignment['name']),
                $count,
            ];
        }
    }
    $html .= html_writer::table($table);
    return $html;
}

/**
 * @param job $job
 * @return string
 */
function render_job_results(job $job): string {
    $counts = $job->get_counts();
    $table = new html_table();
    $table->head = [
        get_string('logentity', 'tool_centricmigrate'),
        get_string('statuscreated', 'tool_centricmigrate'),
        get_string('statusupdated', 'tool_centricmigrate'),
        get_string('statusmapped', 'tool_centricmigrate'),
        get_string('statusskipped', 'tool_centricmigrate'),
        get_string('statusfailed', 'tool_centricmigrate'),
    ];
    $table->attributes['class'] = 'generaltable';
    $entities = array_unique(array_merge(array_keys($counts), []));
    if (empty($entities)) {
        $table->data[] = [get_string('nologs', 'tool_centricmigrate'), 0, 0, 0, 0, 0];
    }
    foreach ($counts as $entity => $results) {
        $table->data[] = [
            s($entity),
            $results['created'] ?? 0,
            $results['updated'] ?? 0,
            $results['mapped'] ?? 0,
            $results['skipped'] ?? 0,
            $results['failed'] ?? 0,
        ];
    }

    $html = html_writer::tag('h3', get_string('summary', 'tool_centricmigrate'));
    $html .= html_writer::table($table);

    $logs = $job->get_logs();
    $logtable = new html_table();
    $logtable->head = [
        get_string('loglevel', 'tool_centricmigrate'),
        get_string('logentity', 'tool_centricmigrate'),
        get_string('logmessage', 'tool_centricmigrate'),
    ];
    $logtable->attributes['class'] = 'generaltable';
    if (empty($logs)) {
        $logtable->data[] = ['', '', get_string('nologs', 'tool_centricmigrate')];
    } else {
        foreach ($logs as $log) {
            $class = $log['level'] === 'error' ? 'text-danger' : ($log['level'] === 'warning' ? 'text-warning' : '');
            $logtable->data[] = [
                s($log['level']),
                s($log['entity'] ?? ''),
                html_writer::span(s($log['message']), $class),
            ];
        }
    }
    $html .= html_writer::table($logtable);
    return $html;
}
