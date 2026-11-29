<?php

namespace App\Services\GeoFlow\Distribution\PlatformApi\Drivers;

use RuntimeException;

/**
 * 登录态失效。与普通失败区分：这类错误重试无用，必须人工换 Cookie。
 */
class UnauthenticatedPlatformException extends RuntimeException {}
