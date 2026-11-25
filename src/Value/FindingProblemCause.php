<?php

namespace App\Value;

enum FindingProblemCause: string
{
    case TIMEOUT = 'timeout';
    case CONNECTION = 'connection';
    case TLS = 'tls';
    case HTTP_STATUS = 'http-status';
    case BROWSER_CRASH = 'browser-crash';
    case EMPTY_SCREENSHOT = 'empty-screenshot';
    case MISSING_IMAGE = 'missing-image';
    case OTHER = 'other';
}
