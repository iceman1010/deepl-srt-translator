<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * DeepL returned HTTP 456: the account / key / cost-control usage limit is
 * exhausted. Retrying cannot succeed; the run must stop immediately.
 */
final class DeeplQuotaExceededException extends DeeplException
{
}
