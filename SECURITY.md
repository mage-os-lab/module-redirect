# Security policy

## Supported versions

| Version | Supported |
| --- | --- |
| 1.x | yes |
| < 1.0 | no |

## Reporting a vulnerability

Please don't open a public GitHub issue for a security problem. Use GitHub's private advisory flow
for this repository (Security, then "Report a vulnerability"), with a concise title and
reproduction steps. The maintainers are notified privately.

## What to expect

- Acknowledgement within five working days.
- Triage and severity assessment within ten working days.
- A fix plan or a published advisory within thirty days of the report, depending on severity.
- Coordinated disclosure; the reporter is credited in the release notes unless they prefer not.

## Scope

In scope:

- An open redirect: any way a request, a stored rule or an imported file can make the module send a
  visitor to a location other than the one the rule's target names, or to another host than the store's
  own for a relative target (`SafeLocation` and the redirect controller are the guard; `docs/matching.md`
  describes it).
- Header injection through a redirect location (a control character reaching the `Location` header).
- A request that makes matching slow or memory-hungry out of proportion to its size (the module matches
  wildcards without regular expressions and caps a request at 8,192 bytes, so either is a defect).
- Authorisation bypass in the admin controllers, the REST routes or the CSV import and export (each
  route needs its own ACL resource; import also needs Save Redirects, and Delete Redirects for Replace
  and Delete).
- Injection (SQL, CSV formula) or cross-site scripting through a rule's fields, in the grid, the form,
  Test a URL, an export file or a log line.
- A response served from a cache that should not have been cached.

Out of scope:

- Issues in Magento / Mage-OS core, MageOS_Seo or unrelated modules.
- Denial of service by sheer volume of requests.
- Findings that need admin access already granted by the merchant. A merchant who may save redirects can
  redirect to any `http` or `https` address by design; that is what the module is for.
- A stored 303 written into the database by hand (it is honoured as the home page by design,
  `docs/matching.md`); and an export file read by a role that holds core's Export permission, which
  exposes every rule, comments included (`docs/import-export.md`).

The GraphQL module (`mage-os/module-redirect-graph-ql`) has its own policy; redirect-target validation is
this module's, so report it here.

## Hardening

- Keep Magento / Mage-OS on a supported security patch level.
- Give integrations only the ACL resources they need: read access (Redirects) is separate from Save
  Redirects and Delete Redirects.
- Grant core's Export permission only to roles you trust to read every rule.
- Run `composer audit` regularly and apply dependency updates.
