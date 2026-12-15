<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class GeoProjectContextRequired extends HttpException
{
    public function __construct(public readonly bool $missingSelection)
    {
        parent::__construct(
            $missingSelection ? 400 : 409,
            $missingSelection ? '请先选择运营项目。' : '该项目尚未绑定站点，请先配置站点。',
        );
    }
}