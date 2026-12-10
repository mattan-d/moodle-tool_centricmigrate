<?php
// Copyright © CentricApp LTD. dev@centricapp.co.il

defined('MOODLE_INTERNAL') || die();

if (empty($hassiteconfig)) {
    return;
}

$pageurl = new moodle_url('/admin/tool/centricmigrate/index.php');
$label = get_string('pluginname', 'tool_centricmigrate');
$caps = ['moodle/site:config', 'tool/centricmigrate:import'];

try {
    if (!$ADMIN->locate('tool_centricmigrate')) {
        $parent = $ADMIN->locate('courses') ? 'courses' : ($ADMIN->locate('tools') ? 'tools' : null);
        if ($parent) {
            $ADMIN->add($parent, new admin_externalpage('tool_centricmigrate', $label, $pageurl, $caps));
        }
    }
    if ($ADMIN->locate('tools') && !$ADMIN->locate('tool_centricmigrate_tools')) {
        $ADMIN->add('tools', new admin_externalpage('tool_centricmigrate_tools', $label, $pageurl, $caps));
    }
} catch (Throwable $e) {
    debugging('tool_centricmigrate settings: ' . $e->getMessage(), DEBUG_DEVELOPER);
}
