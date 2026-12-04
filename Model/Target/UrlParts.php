<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Target;

/**
 * What a redirect target's scheme and host are, in one place (PLAN-I §6.4 step 7).
 *
 * The validator refuses a target at save by it and `SafeLocation` refuses a location at runtime by
 * it, so the two can't drift: a target the validator accepts is one the guard accepts, and a target
 * the guard would always refuse is refused where the person writing it sees why.
 */
class UrlParts
{
    /**
     * A scheme: letters first, then letters, digits, `+`, `-` or `.`, then `:` (RFC 3986).
     */
    private const SCHEME = '/^([A-Za-z][A-Za-z0-9+.\-]*):/';

    /**
     * An http(s) URL's scheme and authority, up to the first `/`, `?` or `#`.
     */
    private const AUTHORITY = '#^(https?)://([^/?\#]*)#i';

    /**
     * The scheme a string starts with, as written, or null when it has none (a relative path).
     *
     * @param string $url
     * @return string|null
     */
    public function scheme(string $url): ?string
    {
        return preg_match(self::SCHEME, $url, $parts) === 1 ? $parts[1] : null;
    }

    /**
     * The host part of an http(s) URL as written, or null for anything that isn't one.
     *
     * The text between `http(s)://` and the first `/`, `?` or `#`.
     *
     * @param string $url
     * @return string|null
     */
    public function rawAuthority(string $url): ?string
    {
        return preg_match(self::AUTHORITY, $url, $parts) === 1 ? $parts[2] : null;
    }

    /**
     * Whether an authority is a plain host, with or without a port.
     *
     * Not empty, with no user name or password (`@`) in front of the host and no `\`, which some
     * browsers read as `/` and so as the end of the host.
     *
     * @param string $authority From rawAuthority()
     * @return bool
     */
    public function isPlainHost(string $authority): bool
    {
        return $authority !== '' && !str_contains($authority, '@') && !str_contains($authority, '\\');
    }

    /**
     * An http(s) URL's lower-cased scheme and host (with port).
     *
     * Null when it isn't an http(s) URL with a plain host.
     *
     * @param string $url
     * @return string|null
     */
    public function authority(string $url): ?string
    {
        $authority = $this->rawAuthority($url);
        if ($authority === null || !$this->isPlainHost($authority)) {
            return null;
        }

        return strtolower((string) $this->scheme($url)) . '://' . strtolower($authority);
    }
}
