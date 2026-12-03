<?php

declare(strict_types=1);

// Published into the document root by deploy.sh and by adopt-current-layout.sh. This file does not
// change between releases: it hands the request to current/public/index.php, so a release goes live
// when the `current` symlink moves and not before. Nothing in the request path needs to know which
// release is being served.
//
// It lives here as its own file rather than as a heredoc inside the shell scripts, because two
// scripts now publish it. A copy of this text in each would be two things to keep in step, and the
// one that fell behind would be the one nobody was looking at.
$entry = dirname(__DIR__) . '/current/public/index.php';

if (!is_file($entry)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "No release is published.\n";
    exit;
}

require $entry;
