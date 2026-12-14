<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Http\Middleware\Concerns;

/**
 * Shared CSRF-exemption behaviour for the framework CSRF middleware
 * wrapper. The base class differs per Laravel version
 * (PreventRequestForgery on 13, ValidateCsrfToken/VerifyCsrfToken on
 * 11/12), so the service provider builds one anonymous subclass per
 * existing base class, all using this trait.
 *
 * @internal
 */
trait EmbassyCsrfExemption
{
    public bool $embassyCsrfExemption = true;

    private $embassyCallback;

    private array $embassyInnerExcept = [];

    public function embassyInit($app, $encrypter, $callback, $inner): void
    {
        // Parent constructor is (Application $app, Encrypter $encrypter)
        // on every supported Laravel version.
        parent::__construct($app, $encrypter);
        $this->embassyCallback = $callback;
        $this->embassyInnerExcept = method_exists($inner, 'getExcludedPaths')
            ? $inner->getExcludedPaths()
            : [];
        $this->except = $this->embassyInnerExcept;
        if (property_exists($inner, 'addHttpCookie')) {
            try {
                $this->addHttpCookie = $inner->addHttpCookie;
            } catch (\Throwable) {
                $prop = new \ReflectionProperty($inner, 'addHttpCookie');
                if (PHP_VERSION_ID < 80100) {
                    $prop->setAccessible(true);
                }
                $this->addHttpCookie = $prop->getValue($inner);
            }
        }
    }

    public function getExcludedPaths()
    {
        $neverVerify = static::$neverVerify ?? [];

        return array_values(array_unique(array_merge(
            $this->embassyInnerExcept,
            $this->except ?? [],
            is_array($neverVerify) ? $neverVerify : []
        )));
    }

    protected function inExceptArray($request)
    {
        if (($this->embassyCallback)($request)) {
            return true;
        }

        foreach ($this->getExcludedPaths() as $except) {
            if (is_callable($except)) {
                if ($except($request)) {
                    return true;
                }

                continue;
            }

            if ($except !== '/') {
                $except = trim((string) $except, '/');
            }

            if ($request->fullUrlIs($except) || $request->is($except)) {
                return true;
            }
        }

        return false;
    }
}
