<div align="center">

<img src="Resources/Public/Icons/Extension.svg" alt="4ALLPORTAL logo" width="120">

# 4ALLPORTAL TYPO3 Extension

[![Packagist Version](https://img.shields.io/packagist/v/fourallportal/fourallportal-typo3-extension)](https://packagist.org/packages/fourallportal/fourallportal-typo3-extension)
[![TER Downloads](https://img.shields.io/endpoint?url=https%3A%2F%2Ftypo3-badges.dev%2Fbadge%2Ffourallportal_typo3_extension%2Fdownloads%2Fshields.json)](https://extensions.typo3.org/extension/fourallportal_typo3_extension)
[![TYPO3](https://img.shields.io/badge/TYPO3-13.4%20%7C%2014-ff8700?logo=typo3&logoColor=white)](https://extensions.typo3.org/extension/fourallportal_typo3_extension)
[![License](https://img.shields.io/packagist/l/fourallportal/fourallportal-typo3-extension)](LICENSE)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/18926/badge)](https://www.bestpractices.dev/projects/18926)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/4ALLPORTAL/4allportal-typo3-extension/badge)](https://scorecard.dev/viewer/?uri=github.com/4ALLPORTAL/4allportal-typo3-extension)
[![SLSA 3](https://slsa.dev/images/gh-badge-level3.svg)](SECURITY.md#verifying-releases)

</div>

Share media from your [4ALLPORTAL](https://www.4allportal.com) DAM directly with your TYPO3
website: this extension is the TYPO3-side counterpart of the
[4ALLPORTAL TYPO3 Connector](https://docs.4allportal.com/4allportal-typo3-connector/latest/).
Assets shared in 4ALLPORTAL are pushed into the TYPO3 file abstraction layer (FAL) and kept
in sync - including renames, moves, metadata updates and deletions.

![Sharing an asset with TYPO3 from the 4ALLPORTAL detail view](docs/images/connector-detail-view.jpg)

## What it does

The extension exposes a small JSON REST API under `/api` that the 4ALLPORTAL connector uses to:

- upload files into a configurable storage and folder path
- read file information
- rename, move and delete files (including cleanup of emptied folders)
- update file metadata (title, description, alternative, keywords, copyright)

Access is restricted to authenticated TYPO3 frontend users via short-lived bearer tokens.

## API

| Method | Route                     | Purpose                                              |
|--------|---------------------------|------------------------------------------------------|
| POST   | `/api/auth`               | Authenticate a frontend user, returns a bearer token |
| POST   | `/api/files`              | Upload a file (multipart)                            |
| GET    | `/api/files/{uid}`        | Get file information                                 |
| PUT    | `/api/files/{uid}`        | Update file metadata                                 |
| DELETE | `/api/files/{uid}`        | Delete a file                                        |
| POST   | `/api/files/{uid}/rename` | Rename a file                                        |
| POST   | `/api/files/{uid}/move`   | Move a file                                          |

All routes except `/api/auth` require an `Authorization: Bearer <token>` header. Parameters,
responses and errors are described in the [API reference](docs/api.md).

## Installation

```bash
composer require fourallportal/fourallportal-typo3-extension
```

Also available in
the [TYPO3 Extension Repository](https://extensions.typo3.org/extension/fourallportal_typo3_extension)
as `fourallportal_typo3_extension`.

The API requires at least one frontend user (`fe_users` record) whose credentials are
configured in the 4ALLPORTAL connector.

Every active frontend user can authenticate against the API. If the site has other frontend
logins (customer areas, communities, ...), put the connector account into a dedicated frontend
user group and enter its uid under *Admin Tools > Settings > Extension Configuration >
fourallportal_typo3_extension > Allowed frontend user groups* (comma-separated for several
groups). Only direct members of these groups can then use the API.

## Documentation

Full installation and configuration guides (including the 4ALLPORTAL side: connector setup,
field mapping, download profiles and sharing triggers) are available in the
[official 4ALLPORTAL TYPO3 Connector documentation](https://docs.4allportal.com/4allportal-typo3-connector/latest/).

## Compatibility

| Extension | TYPO3     | PHP                    |
|-----------|-----------|------------------------|
| 2.x       | 13.4 / 14 | >= 8.2                 |
| 1.x       | 13        | per TYPO3 requirements |

Version 1.x relied on the third-party extension `nng/nnrestapi`; since 2.0 the extension is
dependency-free apart from TYPO3 itself.

## Contributing

Report bugs and request features via
[GitHub issues](https://github.com/4ALLPORTAL/4allportal-typo3-extension/issues). See
[CONTRIBUTING.md](CONTRIBUTING.md) for how to contribute changes and [SECURITY.md](SECURITY.md) for
reporting vulnerabilities.

## Releasing

Releases are driven by git tags following [semantic versioning](https://semver.org). Bump the
version in both `composer.json` and `ext_emconf.php` (they must match), merge to `main`, then push
the tag `v<version>`. Do not create the release by hand, the workflow does that.

- **Packagist** picks up the new tag automatically via its GitHub webhook and publishes the
  version - no manual step. Consumers then get it through `composer require`.
- **GitHub release + TER**: the tag triggers the `Release` workflow. It fails if the tag does not
  match the `composer.json` version, otherwise it
  1. builds the TER archive from the tag and a CycloneDX SBOM (`*.cdx.json`, the extension and
     its direct requirements as external components with version ranges, and the cryptography
     it uses),
  2. attaches both to a draft release together with a signed SBOM attestation and a
     [SLSA Build Level 3](https://slsa.dev/spec/v1.0/levels#build-l3) build provenance
     (`*.sigstore.json`),
  3. waits for approval in the `ter` environment. Write the release notes in the draft before
     approving and only save it: "Publish release" would bypass the approval. Do not
     attach other files, the workflow rejects them. Tags with a suffix such as `v2.1.0-rc1` always
     become a pre-release, regardless of the checkbox in the draft,
  4. publishes the release and uploads exactly this archive to the
     [TER](https://extensions.typo3.org/) (skipped for pre-releases).

  Tags starting with `v` cannot be moved or deleted. If a release fails after tagging and needs a
  code change, bump the version and tag again.

  See [SECURITY.md](SECURITY.md#verifying-releases) for verification. The SBOM is not
  committed to the repository, since it is derived from `composer.json` and would drift from it.

  For local testing, `composer ter:zip [git-ref]` builds the same archive into `Build/dist/`.
  Never upload a locally built archive to the TER: it carries no provenance.

## License

Copyright (c) 2026 4ALLPORTAL GmbH

Licensed under the GNU General Public License, version 2 or (at your option) any later
version. See [LICENSE](LICENSE) for the full text.

SPDX-License-Identifier: `GPL-2.0-or-later`
