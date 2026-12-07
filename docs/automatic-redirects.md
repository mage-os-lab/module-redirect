# Automatic redirects

MageOS_Redirect can look after two situations for you, so a product that is no longer for sale does
not leave visitors, and search engines, on a "page not found":

1. **Disabled products.** The address of a product that is disabled is sent to one of its
   categories. Nothing is stored; the decision is made when the address is requested.
2. **Removed products.** When a product is deleted, hidden or taken off a website, its addresses are
   saved as ordinary redirect rules that you can see, edit and delete in the grid.

Both are **off by default**, for each store view, under **Stores › Configuration › MageOS SEO ›
Redirects › Automatic Redirects**. Installing the module changes nothing until you turn them on: a redirect
the shop makes on its own is a decision about your site's addresses, and that decision is yours.

| Setting | Default | Meaning |
|---|---|---|
| Redirect Disabled Products | No | The address of a disabled product goes to a category. |
| Redirect Removed Products | No | Deleting, hiding or unassigning a product saves its addresses as rules. |
| Redirect Type | 301 | The status code automatic redirects use (301, 302, 307 or 308). |
| If the Category Is Not Available | Home page | What happens when the category a redirect points to is switched off or deleted. |
| Custom URL | empty | For the "custom URL" fallback. |
| Keep Automatic Redirects For (Days) | empty | After this many days the rules the module made are switched off. Empty keeps them for ever. |

Every setting is per store view, so one website can redirect and another not. The two switches are
read for the store view a URL belongs to, never for the admin scope you happen to be editing in.

## Which category

For a disabled or removed product the module picks, in this order:

1. the category the URL itself belongs to, when it is a category-path URL such as
   `women/tops/shirt.html`, if that category is switched on in the store view;
2. otherwise the **deepest** switched-on category the product is assigned to in the store view's own
   category tree;
3. when two are equally deep, the one with the lowest position in the category tree (what you set by dragging categories in
   the admin tree), then the lowest category ID.

"Switched on" means the visitor can reach the category's page in that store view: it is active and
has a URL there.

## Disabled products

With the switch on, a request that Magento would answer with "page not found" is looked up: if the
path is a product's own address and that product is **disabled in this store view**, the visitor is
redirected to the category chosen above. Enable the product again and its page works at once; there
is nothing to clean up, because nothing was stored.

Status is read for the store view, so a product disabled on one website and enabled on another
redirects only on the first.

**Privacy.** With this on, a disabled product's address answers with a redirect instead of core's
404, so anyone who guesses the address learns that the product exists, and which category it is in.
If you keep pre-launch products disabled, leave this off for those store views. The "404" fallback
removes the signal only when no category is reachable.

**Which addresses.** A product's own address (`shirt.html`) is always handled. Its category-path
addresses (`women/shirt.html`) are handled only if the store keeps category-path rewrites
(**Stores › Configuration › Catalog › Catalog › Search Engine Optimization › Generate
"category/product" URL Rewrites**, setting `catalog/seo/generate_category_product_rewrites`).
With Magento's default (off), Magento itself finds a category-path address only for products that
are in the category listing, which a disabled product is not, so those addresses stay an ordinary
"page not found". Magento 2.4.7 is the exception: it keeps category-path rewrites for products saved
at All Store Views even with that setting off, so there those addresses are handled too. If you need
them covered, add a not-found-only rule with a wildcard, or turn on
category-path rewrites.

Order of precedence: a not-found-only rule you wrote wins over this. A new product that takes over
the address wins over everything, because Magento serves it before any redirect is considered.

A redirect of this kind is **not counted** in a rule's hits (there is no rule), and it is the same
in the GraphQL `route` query.

## Removed products

With "Redirect Removed Products" on for a store view, these actions save that store view's addresses
of the product as rules, before Magento deletes them:

| Action | Covered |
|---|---|
| Delete a product (admin, mass delete, REST, repository) | Every store view |
| Save a product as "Not Visible Individually" (all store views, or one store view) | The store views whose address Magento removes |
| Save a product with a website unticked | That website's store views |
| Mass "Update attributes" setting Visibility to "Not Visible Individually" | The store view chosen in the action |
| Mass "Update product websites › Remove" | The removed websites' store views |
| Import with the "Delete" behaviour | Every store view |

All of the product's addresses are read, including the old addresses Magento keeps as 301 history
after a URL key change, so those keep working too.

Each address becomes one rule, per store view, with:

- **source** `auto` (shown as "Automatic" in the grid, and filterable);
- **not-found-only**: the rule applies only where Magento would answer "page not found". An
  automatic rule is never checked ahead of Magento's own addresses, so it can never hide a page that
  exists, such as a new product that reuses the URL key. The validator refuses an automatic rule
  that is not not-found-only;
- **target** the chosen category, **status** from "Redirect Type";
- **expiry** from "Keep Automatic Redirects For (Days)" when that is set (see below);
- a comment naming the product ID.

The rules are made **after** the change has been committed, so a save that fails or is rolled back
creates nothing. A rule is not made when a rule for that path already exists in the store view
(yours, or an earlier automatic one, or one for all store views). Mass attribute updates, mass
website changes and each import bunch end in one change event, so they clear the caches once.
Product deletes (admin mass delete, REST, repository) are one event per product, because core
deletes products one by one, each in its own transaction.

Re-removal: when an automatic rule already exists for a path and store view, active or not
(including one the expiry job deactivated), no new rule is made. Re-hiding a product after its rule
expired leaves that URL to the 404 page, unless you re-activate the rule and set a new expiry.

Addresses containing `*` or `?` are **skipped** (a warning is logged, at most once an hour): written
into a rule they would become a wildcard or a query rule and match addresses that were never the
product's. Add such a rule by hand if you need one.

If a rule cannot be saved (for example, the path is longer than 255 characters) the others are still
made, the product change stays saved, and a critical entry is logged, at most once an hour, with the
first cause.

### When a product has no category

A product with no category you could send visitors to, and a product deleted by an **import**
(the import removes the product and its category links before Magento's event fires), have no
category to point at. The rule is then aimed at the store view's **root category**, which has no page
of its own, so the "If the Category Is Not Available" fallback answers when the address is
requested. Change the fallback later and these rules follow it.

### Expiry

Google advises keeping redirects for at least a year, so the default is to keep them for ever.
Set "Keep Automatic Redirects For (Days)" to have the rules switched off after that long; the
hourly expiry job switches them off (see `expiry-and-hits.md`: a rule can serve up to an hour past
its date). The value is read when the rule is made; changing it later does not change existing
rules.

## When the category is not available

A rule's category can later be switched off or deleted. An **automatic** rule does not then skip
and let a 404 show, as a rule of your own would; it answers with the fallback you chose for the
store view:

| Fallback | Visitor gets |
|---|---|
| Home page (default) | A redirect to the store's home page, with the rule's status code. |
| 410 Gone | The "page not found" page with status 410, telling search engines the page is gone for good. |
| 404 Not Found | Nothing is answered; Magento's ordinary "page not found". |
| Custom URL | A redirect to the path or address you gave; empty is the same as 404. |

The custom URL is checked when you save the configuration: an absolute `http` or `https` address,
or a path on the store, with no line breaks or other control characters. It passes the same
open-redirect guard as every redirect target when it is used. It also passes the same loop guard as
a rule: where the custom URL is the very address that was asked for (it names a removed or disabled
product's own URL), following it would redirect that URL to itself. So for that address the fallback
is not used: the next matching rule answers, or Magento's ordinary "page not found". This is logged
at most once an hour.

**Why the default is the home page.** It always exists, so a visitor is never left on an error. But
Google may read many redirects to the home page as "soft 404" errors, because the home page has
nothing to do with the page that was asked for. If many of your products have no replacement, "410
Gone" or "404 Not Found" is the more honest choice.

The fallback is also used by the disabled-product redirect when the product has no switched-on
category.

**A stored Redirect Type of 410.** The form offers 301, 302, 307 and 308, but a status code written to a config
file or the database by hand is honoured when the module can answer with it. With 410 every automatic
answer is "410 Gone" with no location: the disabled-product redirect, the rules made for removed
products (a 410 rule with a category target, which the validator accepts), and the fallback, whatever
its setting. A stored value that is not a status code the module can answer with (such as `999`) is
ignored: no disabled-product redirect, no automatic rules for that store view, and a warning in the
log once an hour. Saving through the admin or `config:set` refuses such a value. That includes 303:
only a manual rule can hold it (written into the database by hand,
[matching.md](matching.md#a-hand-written-303)); an automatic rule that holds 303 is skipped.

**Priority.** Automatic rules are created with priority 10, a manual rule's default being 0, so
where a manual rule and an automatic one are equally specific the manual one wins
([matching.md](matching.md#priority)). It is the rule's priority that decides, not its source: you can
give an automatic rule a lower number than a manual one.

## What is not covered

- **A product changed straight in the database**, or by a tool that bypasses Magento's product
  model and resource model, is not seen. The same goes for the import's "Add/Update" behaviour: an
  import that changes visibility or websites of existing products does not go through the capture
  points; only the import's *Delete* behaviour does.
- **Mass visibility change at "All Store Views".** Magento deletes no addresses there (it only
  deletes for the store view of the action), so nothing is captured either.
- **Category-path addresses with default settings.** Only stored addresses are captured; see "Which
  addresses" above.
- **Disabling a product** is not a removal: Magento keeps a disabled product's addresses, so the
  disabled-product redirect handles it.
- **Products removed in a store view where the switch was off** at that moment; turning it on later
  does not go back.
- **Catalog changes made while the module is disabled.**

## How it is wired

For developers. The plugin list is frozen (adding or removing one needs the integration sandbox
deleting, because compiled interceptors hard-code plugin classes):

- `Plugin\Automatic\ProductResourcePlugin`: `beforeDelete` / `afterDelete` on
  `Magento\Catalog\Model\ResourceModel\Product`.
- `Plugin\Automatic\ProductActionPlugin`: `before` / `after` on `updateAttributes` and
  `updateWebsites` of `Magento\Catalog\Model\Product\Action`.
- Observers: `catalog_product_save_before` (read), `catalog_product_save_commit_after` (create),
  `catalog_product_import_bunch_delete_commit_before` (read) and
  `catalog_product_import_bunch_delete_after` (create).

`Model\Automatic\RewriteCapture` reads and, after the commit, keeps only the paths that are really
gone (re-reading them, except for website removal and the import, where core's own deletion may
come later in the same event). The re-read goes through `Magento\UrlRewrite\Model\UrlFinderInterface`
after the operation commits. `RuleCreator` saves the rules through the repository inside one
`ChangeBuffer::collect()`. `ProductRedirect` is what the matcher asks in the not-found stage once
no not-found-only rule matched, and `Fallback` answers for an automatic rule whose category is
unavailable.
