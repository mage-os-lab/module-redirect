<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Target;

/**
 * Carries the request's query string over to a redirect's location (PLAN-I §6.4 step 8), so
 * campaign parameters such as `utm_source` survive a redirect.
 *
 * The request's parameters are added after the location's own; where both name the same
 * parameter, the location's wins and the request's is dropped. Parameters are kept as written
 * rather than parsed and rebuilt, so `a[]=1&a[]=2` stays as it was. Any character that has no
 * business in a query string — a space, a quote, `<`, a control character — is percent-encoded on
 * the way, so nothing from the request reaches the Location header unencoded. A fragment on the
 * location stays at the end.
 *
 * Whether to carry the query at all is the store view's `keep_query` setting, which the matcher
 * checks.
 */
class QueryMerger
{
    /**
     * Every character a query parameter may hold as is: RFC 3986 unreserved and sub-delimiters,
     * `:`, `@`, `/`, `?`, and `%` for what is already encoded.
     */
    private const UNSAFE = '/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/?%]/';

    /**
     * The location with the request's parameters added.
     *
     * @param string $location An absolute URL from SafeLocation
     * @param string $requestQuery The request's query string, without `?`
     * @return string
     */
    public function merge(string $location, string $requestQuery): string
    {
        $requestParameters = $this->parameters($requestQuery);
        if ($requestParameters === []) {
            return $location;
        }
        $fragment = '';
        $hash     = strpos($location, '#');
        if ($hash !== false) {
            $fragment = substr($location, $hash);
            $location = substr($location, 0, $hash);
        }
        [$base, $query] = array_pad(explode('?', $location, 2), 2, '');

        $parameters = $this->parameters($query);
        $taken      = [];
        foreach ($parameters as $parameter) {
            $taken[$this->name($parameter)] = true;
        }
        foreach ($requestParameters as $parameter) {
            if (!isset($taken[$this->name($parameter)])) {
                $parameters[] = $this->encode($parameter);
            }
        }

        return $base . '?' . implode('&', $parameters) . $fragment;
    }

    /**
     * A query string's parameters, empty ones dropped.
     *
     * @param string $query
     * @return string[]
     */
    private function parameters(string $query): array
    {
        return array_values(array_filter(
            explode('&', ltrim($query, '?')),
            static fn (string $parameter): bool => $parameter !== ''
        ));
    }

    /**
     * A parameter's name, decoded, which is what a conflict is decided on.
     *
     * @param string $parameter `name=value`, or `name`
     * @return string
     */
    private function name(string $parameter): string
    {
        return urldecode(explode('=', $parameter, 2)[0]);
    }

    /**
     * A request parameter with every character outside the safe set percent-encoded.
     *
     * @param string $parameter
     * @return string
     */
    private function encode(string $parameter): string
    {
        return (string) preg_replace_callback(
            self::UNSAFE,
            static fn (array $character): string => rawurlencode($character[0]),
            $parameter
        );
    }
}
