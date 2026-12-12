<?php
// Fake of Unraid's webGui/include/Wrappers.php: only what check.php uses.
function parse_plugin_cfg($plugin, $sections = false)
{
    return ['display' => ['locale' => '']];
}
function _var(&$name, $key = null, $default = '')
{
    return $key === null ? ($name ?? $default) : ($name[$key] ?? $default);
}
