# Magento 2 Energetic Collector

![Magento 2 Energetic](media/M2Energetic.png)

This is utility module for main [`energetic/m2-energetic` module](https://github.com/EnergeticSQL/m2-energetic). You only need this module in non-production (development) Magento 2 installation, which mirrors your production code and when your project is feature-rich with extensive functionality on product pages. In other words it applies when you have a large list of SQL queries executed on PDP (product detail page).

## Requirements

- PHP 8.2–8.5+

## Compatibility

- Magento Open Source / Commerce 2.4.6–2.4.10+
- MageOS 3.0.0–4.0.0+
- Hyva
- [Opengento FrankenPHP](https://github.com/opengento/magento2-frankengento)
- [MageOS Labs module worker mode](https://github.com/mage-os-lab/module-worker-mode)

## Installation

From your Magento root directory, run:

```bash
composer require energetic/m2-energetic-collector
bin/magento module:enable Energetic_M2EnergeticCollector
bin/magento setup:upgrade
bin/magento cache:flush
```

## Configuration

This Magento module doesn't expose configurable options.

## Collect samples command

`energetic-collector:collect-samples` prepares input data for schedule generation. It dispatches real frontend requests to the selected store(s) and records the SQL queries M2Energetic collects for each request. It iterates over the selected product paths and request variations: cold and hot cache states, and guest and logged-in customer sessions where customer IDs are supplied. Each request runs through Magento's CLI URL requester.

Before collecting, the command clears and recreates the sample directories for the selected full action name, removing existing samples there. It also clears Magento cache before dispatching requests. Run this only in a non-production Magento environment that mirrors the target store, with Energetic enabled, `MAGE_MODE=production`, `block_html` cache enabled, and `full_page` cache disabled.

Collected SQL samples are written under `var/energetic/samples/<full_action_name>/`, organized by request state (`cold` or `hot`), product type, and visitor type (`guest` or `customer`). Hyva samples use `var/energetic/samples/hyva/<full_action_name>/`. The command also writes `samples.txt` metadata in the selected output directories and `var/energetic/samples/metadata_tables.yaml`, which are used by schedule generation.

Example, run from the Magento root:

```bash
bin/magento energetic-collector:collect-samples \
    --store-id=2 \
    --path=/my-product.html [or --auto]
```

Syntax: `bin/magento energetic-collector:collect-samples [full_action_name] [options]`. The optional `full_action_name` argument defaults to `catalog_product_view`, currently the only supported action. At least one of `--store-id` or `--hyva-store-id` is required; if both are provided, they must be different. Specify at least one `--path` or use `--auto`; these cannot be combined. Explicit paths resolving to products on the store homepage are rejected. `--store-id` must refer to a Luma/standard-theme store and `--hyva-store-id` to a Hyva store.

| Argument or option | Description |
| --- | --- |
| `full_action_name` | Optional Magento full action name. Defaults to `catalog_product_view`; currently the only supported value. |
| `--store-id=ID` | Luma/standard-theme store ID to collect. Required unless `--hyva-store-id` is provided. |
| `--hyva-store-id=ID` | Optional Hyva store ID. Collects its samples separately under `var/energetic/samples/hyva/`. Can be combined with `--store-id`. |
| `--path=PATH` | Explicit frontend product request path, e.g. `/my-product.html`. Repeat for multiple paths. Required unless `--auto` is used. Paths resolving to homepage products are rejected. |
| `--customer-id=ID` | Customer ID to emulate as logged in for requests on `--store-id`. The customer must be valid for that store's website when customer accounts are website-scoped. By default both guest and customer variations are collected. |
| `--hyva-customer-id=ID` | Customer ID to emulate as logged in for requests on `--hyva-store-id`; subject to the same website-scope validation. |
| `--exclude-cold-variation` | Skip cold-cache requests. Cannot be combined with `--exclude-hot-variation`. |
| `--exclude-hot-variation` | Skip hot-cache requests. Cannot be combined with `--exclude-cold-variation`. |
| `--exclude-guest-variation` | Skip guest requests and collect logged-in requests instead. Requires at least one of `--customer-id` or `--hyva-customer-id`. |
| `--exclude-customer-variation` | Skip logged-in customer requests. Cannot be combined with `--exclude-guest-variation`. |
| `--auto` | Automatically select representative product paths across supported product types: bundle, configurable, grouped, downloadable, virtual, and simple. Excludes homepage products, products already selected, and their linked products where applicable. Cannot be combined with `--path`. |
| `--seed=INTEGER` | Optional integer seed for reproducible pseudo-random ordering of automatic product picks. Only relevant with `--auto`. |

`--customer-id` requires `--store-id`; `--hyva-customer-id` requires `--hyva-store-id`. Both options may be specified if collecting customer variations for both stores.

When using `--path`, choose a product whose page exercises as many of the store's enabled product-page features as possible—for example, related products, upsells, and customer reviews/comments. This gives the collector a richer set of representative SQL queries to use when generating schedules.

## Generate schedules command

`energetic-collector:generate-schedules` packages the collected YAML samples and root-level `metadata_tables.yaml`, submits them to the schedule-generation service, waits for processing, then downloads and installs the returned schedule files under `var/energetic/schedules/custom/`. The command requires `energetic/api_key` in `app/etc/env.php`, collected samples in `var/energetic/samples/`, and PHP's `ext-zip` extension. It requests confirmation before submitting a new job because an accepted schedule-generation request costs `$10.00`.

Run from the Magento root to create and submit a new schedule job:

```bash
bin/magento energetic-collector:generate-schedules
```

Use `--yes` (or `-y`) to skip the interactive charge confirmation. The generated schedules are installed as the `custom` schedule set; to use them, set `energetic.schedule_type` to `custom` in `app/etc/env.php`.

If the command reports a job ID after a recoverable error or interruption, resume or check that job by passing its ID:

```bash
bin/magento energetic-collector:generate-schedules <job_id>
```

The job ID must be exactly 32 lowercase hexadecimal characters. A resume does not create a new job or upload the samples again; if the service still requires confirmation before a charge, the command prompts unless `--yes` is supplied. The command stages and validates downloaded YAML files before replacing `var/energetic/schedules/custom/`, preserving the existing schedules if installation fails.

| Argument or option | Description |
| --- | --- |
| `[job_id]` | Optional existing schedule job ID to resume or check. Omit to package and submit the current samples as a new job. |
| `--yes`, `-y` | Skip the interactive confirmation for the `$10.00` schedule-generation charge. |
