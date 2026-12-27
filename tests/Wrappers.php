<?PHP
/* Stands in for the file of the same name in the web interface of Unraid, where there is none. It
 * reads settings the way Unraid 7.0.0 does, which is also the strictest: it throws a TypeError for a
 * damaged file. */
function parse_plugin_cfg($plugin, $sections = false, $scanner = INI_SCANNER_NORMAL) {
	global $docroot;
	$read = fn($file) => parse_ini_string(strip_tags(html_entity_decode(preg_replace('/^#.*$/m', '', file_get_contents($file)))), $sections, $scanner);
	$cfg = $read("$docroot/plugins/$plugin/default.cfg");
	$saved = "/boot/config/plugins/$plugin/$plugin.cfg";
	return file_exists($saved) ? array_replace_recursive($cfg, $read($saved)) : $cfg;
}
?>
