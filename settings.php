<?php
// Copyright © CentricApp LTD. dev@centricapp.co.il

defined('MOODLE_INTERNAL') || die();

$pageurl = new moodle_url('/admin/tool/centricmigrate/index.php');
$label = get_string('pluginname', 'tool_centricmigrate');
$caps = ['moodle/site:config', 'tool/centricmigrate:import'];

try {
    // Root external pages appear as links on Site administration → General.
    if (!$ADMIN->locate('tool_centricmigrate')) {
        $ADMIN->add('root', new admin_externalpage('tool_centricmigrate', $label, $pageurl, $caps));
    }
    if ($ADMIN->locate('courses') && !$ADMIN->locate('tool_centricmigrate_courses')) {
        $ADMIN->add('courses', new admin_externalpage('tool_centricmigrate_courses', $label, $pageurl, $caps));
    }
    if ($ADMIN->locate('tools') && !$ADMIN->locate('tool_centricmigrate_tools')) {
        $ADMIN->add('tools', new admin_externalpage('tool_centricmigrate_tools', $label, $pageurl, $caps));
    }
} catch (Throwable $e) {
    debugging('tool_centricmigrate settings: ' . $e->getMessage(), DEBUG_DEVELOPER);
}
