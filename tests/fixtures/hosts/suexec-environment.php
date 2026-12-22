<?php

declare(strict_types=1);

// Prepended to every PHP request on the suexec stand-in: PHP sees only the server variables that
// Apache's suexec passes to a CGI process (`safe_env_lst` in its support/suexec.c), and its own. After a
// second rewrite, `REQUEST_URI` is the path the first one led to, as measured on such a host.
$passed = explode(' ', 'AUTH_TYPE CONTENT_LENGTH CONTENT_TYPE CONTEXT_DOCUMENT_ROOT CONTEXT_PREFIX DATE_GMT DATE_LOCAL DOCUMENT_NAME'
    . ' DOCUMENT_PATH_INFO DOCUMENT_ROOT DOCUMENT_URI GATEWAY_INTERFACE HTTPS LAST_MODIFIED PATH_INFO PATH_TRANSLATED QUERY_STRING'
    . ' QUERY_STRING_UNESCAPED REMOTE_ADDR REMOTE_HOST REMOTE_IDENT REMOTE_PORT REMOTE_USER REDIRECT_ERROR_NOTES REDIRECT_HANDLER'
    . ' REDIRECT_QUERY_STRING REDIRECT_REMOTE_USER REDIRECT_SCRIPT_FILENAME REDIRECT_STATUS REDIRECT_URL REQUEST_METHOD REQUEST_URI'
    . ' REQUEST_SCHEME SCRIPT_FILENAME SCRIPT_NAME SCRIPT_URI SCRIPT_URL SERVER_ADMIN SERVER_NAME SERVER_ADDR SERVER_PORT'
    . ' SERVER_PROTOCOL SERVER_SIGNATURE SERVER_SOFTWARE UNIQUE_ID USER_NAME TZ'
    . ' PHP_SELF REQUEST_TIME REQUEST_TIME_FLOAT');
foreach (array_keys($_SERVER) as $name) {
    if (preg_match('/\A(?:HTTP|SSL)_/', (string) $name) !== 1 && !in_array($name, $passed, true)) {
        unset($_SERVER[$name]);
    }
}
['REQUEST_URI' => $uri, 'QUERY_STRING' => $query] = $_SERVER;
$redirected = $_SERVER['REDIRECT_URL'] ?? null;
if (is_string($uri) && is_string($query) && is_string($redirected) && rawurldecode(explode('?', $uri)[0]) !== $redirected) {
    $_SERVER['REQUEST_URI'] = $query === '' ? $redirected : "$redirected?$query";
}
unset($name, $passed, $uri, $query, $redirected);
