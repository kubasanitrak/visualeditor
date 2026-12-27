<?php
/**
 * Is this request made on this machine? For the tools that answer on
 * localhost only (install.php, tools/setup.php). On hosting where a proxy
 * sits in front of PHP, every visitor can appear as 127.0.0.1; such proxies
 * add a forwarding header, so a request that carries one is not local.
 */
function ve_is_local_request(): bool
{
    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_VIA', 'HTTP_CF_CONNECTING_IP'] as $h) {
        if (!empty($_SERVER[$h])) return false;
    }
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
}
