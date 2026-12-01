# Third-party code

FloppyOps Lite has no package manager files (no composer.json, package.json or
requirements.txt), so Dependabot has nothing to scan. The only bundled
third-party code is listed here and has to be updated by hand.

| Library | Version | File | License | Source |
|---|---|---|---|---|
| Chart.js | 4.6.2 | `js/chart.umd.min.js` | MIT | npm `chart.js@4.6.2`, `dist/chart.umd.min.js` |

Checksums of the bundled file:

- npm tarball integrity: `sha512-xachB+pPHjp0syJi7llUBA1w3kMYl6NF3o7eVrvjnWCT+IB2zMaF2pX5UYDiwbbfsioFEIRnAjreNOMsGj5TIA==`
- `js/chart.umd.min.js` SHA-256: `3f288f4f26882c26b58931fb586a9b4f30370b5de38d69dc005b0bd05b08e113`

Known vulnerabilities (checked 2026-12-01): none for Chart.js 4.x. The only
published CVE for Chart.js, CVE-2020-7746 (prototype pollution), affects
versions before 2.9.4.

Not bundled, only referenced by name: the fonts "Outfit" and "JetBrains Mono"
appear in the CSS font stacks. They are not downloaded, so the browser falls
back to its system fonts.

## Updating Chart.js

```bash
v=4.x.y
curl -sLO https://registry.npmjs.org/chart.js/-/chart.js-$v.tgz
# compare with the "integrity" value from https://registry.npmjs.org/chart.js/$v
echo "sha512-$(openssl dgst -sha512 -binary chart.js-$v.tgz | base64 -w0)"
tar xzf chart.js-$v.tgz package/dist/chart.umd.min.js
cp package/dist/chart.umd.min.js js/chart.umd.min.js
sha256sum js/chart.umd.min.js
```

Then bump the `?v=` query in the `<script src="js/chart.umd.min.js?v=...">` tag
in `index.php` and update the table and checksums above.

GitHub Dependabot is enabled for the repository. If GitHub Actions workflows are
added later, add a `.github/dependabot.yml` with the `github-actions` ecosystem.
