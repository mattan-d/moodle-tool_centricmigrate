<?php
// Copyright © CentricApp LTD. dev@centricapp.co.il

defined('MOODLE_INTERNAL') || die();

$context = context_system::instance();
$canimport = $hassiteconfig || has_capability('tool/centricmigrate:import', $context);
if (!$canimport) {
    return;
}

$ADMIN->add('root', new admin_category(
    'centricmigrate',
    get_string('pluginname', 'tool_centricmigrate')
));
$ADMIN->add('centricmigrate', new admin_externalpage(
    'tool_centricmigrate',
    get_string('pluginname', 'tool_centricmigrate'),
    new moodle_url('/admin/tool/centricmigrate/index.php'),
    ['moodle/site:config', 'tool/centricmigrate:import']
));
$ADMIN->add('courses', new admin_externalpage(
    'tool_centricmigrate_courses',
    get_string('pluginname', 'tool_centricmigrate'),
    new moodle_url('/admin/tool/centricmigrate/index.php'),
    ['moodle/site:config', 'tool/centricmigrate:import']
));
$ADMIN->add('tools', new admin_externalpage(
    'tool_centricmigrate_tools',
    get_string('pluginname', 'tool_centricmigrate'),
    new moodle_url('/admin/tool/centricmigrate/index.php'),
    ['moodle/site:config', 'tool/centricmigrate:import']
));
