# Changelog

All notable changes to this project will be documented in this file.

## [0.7.5](https://github.com/descope/descope-php/compare/v0.7.4...v0.7.5) (2026-12-06)


### Features

* **auth:** verify ML-DSA-44 session tokens ([#158](https://github.com/descope/descope-php/issues/158)) ([b59ea55](https://github.com/descope/descope-php/commit/b59ea55107ff76cbfd3f276e840027f0c3bf5f83))


### Bug Fixes

* **auth:** accept only session tokens in session verification ([#153](https://github.com/descope/descope-php/issues/153)) ([c90b77f](https://github.com/descope/descope-php/commit/c90b77f0d4eb1d0d2d8979e1ec837762f89190e4))
* **auth:** verify session tokens with the JWK's alg ([#156](https://github.com/descope/descope-php/issues/156)) ([ccd020f](https://github.com/descope/descope-php/commit/ccd020febac212b5f5e636a364675136a3efa339))

## [0.7.4](https://github.com/descope/descope-php/compare/v0.7.3...v0.7.4) (2026-12-03)


### Features

* **auth:** validate ES256 and ES384 session tokens ([#155](https://github.com/descope/descope-php/issues/155)) ([b5b43b0](https://github.com/descope/descope-php/commit/b5b43b0eab4ce0295c6e6a22259b266f2fdc15d2))
* **sso:** support SAML accepted audiences in management SSO settings ([#150](https://github.com/descope/descope-php/issues/150)) ([6959a9a](https://github.com/descope/descope-php/commit/6959a9a588762632749f33d90305240273fb22a2))

## [0.7.3](https://github.com/descope/descope-php/compare/v0.7.2...v0.7.3) (2026-11-09)


### Bug Fixes

* **auth:** keep signing keys through a fetch outage for up to one hour and space failed refreshes ([#149](https://github.com/descope/descope-php/issues/149)) ([aaba718](https://github.com/descope/descope-php/commit/aaba7182224059d7b074f12877aa4f3e049b5705))
* **auth:** rate limit unknown kid refetch and keep cached signing keys on fetch failure ([#148](https://github.com/descope/descope-php/issues/148)) ([20bc561](https://github.com/descope/descope-php/commit/20bc561e182af1fb9a1f3c36fe18389c5ee781a5))
* **sdk:** populate roles, permissions and tenants in auth responses ([#144](https://github.com/descope/descope-php/issues/144)) ([794b95f](https://github.com/descope/descope-php/commit/794b95f530ec189580a0309c117cc9995f8dc6cd))
* **sdk:** refresh expired sessions in verifyAndRefreshSession() ([#145](https://github.com/descope/descope-php/issues/145)) ([b1968ce](https://github.com/descope/descope-php/commit/b1968cec0159479a6a905e94ad71d33b24eaf0e5))

## [0.7.2](https://github.com/descope/descope-php/compare/v0.7.1...v0.7.2) (2026-10-15)


### Features

* **auth:** support an auth management key for disabled auth methods ([#135](https://github.com/descope/descope-php/issues/135)) ([9dd7ed3](https://github.com/descope/descope-php/commit/9dd7ed36036bb55c26a8603d4ab49ac24d0b8cee))


### Bug Fixes

* **sdk:** accept federated OIDC app issuers and pass audience through verify() ([#143](https://github.com/descope/descope-php/issues/143)) ([25bb86a](https://github.com/descope/descope-php/commit/25bb86a5128fab154ca80440bb0d0e5d2fb0f16b))

## [0.7.1](https://github.com/descope/descope-php/compare/0.7.0...v0.7.1) (2026-08-28)


### Features

* [PHP] Add created/modified time search params to searchAll() ([#133](https://github.com/descope/descope-php/issues/133)) ([cfe7c8f](https://github.com/descope/descope-php/commit/cfe7c8fdb0353d8861900a9c1f2d525503d7368c))


### Bug Fixes

* make release-please tags Packagist-compatible ([#140](https://github.com/descope/descope-php/issues/140)) ([0c32381](https://github.com/descope/descope-php/commit/0c3238138ef59f3a5a81140fdd43bfa09bd8cf85))
* **user:** send password as plain string in set-password endpoints ([#139](https://github.com/descope/descope-php/issues/139)) ([bfc6890](https://github.com/descope/descope-php/commit/bfc6890e01ec4ed82d542f4377dcbec91b087ad2))

## [0.6.6](https://github.com/descope/descope-php/compare/descope-php-v0.6.5...descope-php-v0.6.6) (2026-08-28)


### Features

* [PHP] Add created/modified time search params to searchAll() ([#133](https://github.com/descope/descope-php/issues/133)) ([cfe7c8f](https://github.com/descope/descope-php/commit/cfe7c8fdb0353d8861900a9c1f2d525503d7368c))
* **http:** add configurable request timeout ([#131](https://github.com/descope/descope-php/issues/131)) ([fd0509f](https://github.com/descope/descope-php/commit/fd0509fb902d3bb9cdc221a70bf5e347f6ef9018))


### Bug Fixes

* **sdk:** hardening ([#126](https://github.com/descope/descope-php/issues/126)) ([e63afaf](https://github.com/descope/descope-php/commit/e63afaff5c114f23bbc19202afdab026a947287f))
* **user:** send password as plain string in set-password endpoints ([#139](https://github.com/descope/descope-php/issues/139)) ([bfc6890](https://github.com/descope/descope-php/commit/bfc6890e01ec4ed82d542f4377dcbec91b087ad2))

## [0.6.5](https://github.com/descope/descope-php/compare/descope-php-v0.6.4...descope-php-v0.6.5) (2026-07-09)


### Features

* **sdk:** complete management SDK go-parity + fix mgmt user logout ([#123](https://github.com/descope/descope-php/issues/123)) ([6e96618](https://github.com/descope/descope-php/commit/6e966186cbf288e50db9046acef8f35edfb795da))

## [0.6.4](https://github.com/descope/descope-php/compare/descope-php-v0.6.3...descope-php-v0.6.4) (2026-07-06)


### Features

* **sdk:** implement management sdk parity between php-sdk and go-sdk ([#122](https://github.com/descope/descope-php/issues/122)) ([a74818a](https://github.com/descope/descope-php/commit/a74818a5106cf76aa9fab738d5670a1970d15774))


### Bug Fixes

* **sdk:** scope endpoint base-url state per instance to harden jwks host ([#118](https://github.com/descope/descope-php/issues/118)) ([3d8be95](https://github.com/descope/descope-php/commit/3d8be95d127183c8544d31fff2fcc09d72e246a5))
* **sdk:** verify JWT claims before returning them ([#121](https://github.com/descope/descope-php/issues/121)) ([a7864e2](https://github.com/descope/descope-php/commit/a7864e2748225b132911130c127f763a3d966bb7))
* **security:** scope JWKS and credential hosts to per-instance config ([3d8be95](https://github.com/descope/descope-php/commit/3d8be95d127183c8544d31fff2fcc09d72e246a5))

## [0.6.3](https://github.com/descope/descope-php/compare/descope-php-v0.6.2...descope-php-v0.6.3) (2026-06-22)


### Features

* **http:** also retry on transient status code 520 ([#111](https://github.com/descope/descope-php/issues/111)) ([9a4d769](https://github.com/descope/descope-php/commit/9a4d769506e12635e902e3c04be40d1f8f058aff))
* **http:** retry requests on transient error status codes ([#104](https://github.com/descope/descope-php/issues/104)) ([4c6d78c](https://github.com/descope/descope-php/commit/4c6d78cf6750dc5f0d7e0e362647cc04e0a40b31))


### Bug Fixes

* stored XSS and client-trust vulnerabilities in sample app ([#102](https://github.com/descope/descope-php/issues/102)) ([f79156b](https://github.com/descope/descope-php/commit/f79156b5c0b748e4b2bac267a0ba910fc7494fc2))

## [0.6.2](https://github.com/descope/descope-php/compare/descope-php-v0.6.1...descope-php-v0.6.2) (2026-03-14)


### Features

* add tenant role parameters to user search ([#60](https://github.com/descope/descope-php/issues/60)) ([ef278de](https://github.com/descope/descope-php/commit/ef278de18640d19a876504a02a37871abf6f4fbf))
* Added JWK Caching and Support for Laravel 11 ([#32](https://github.com/descope/descope-php/issues/32)) ([eb3f69b](https://github.com/descope/descope-php/commit/eb3f69b0bb5b8461bc56df9a6af8cf3979bd5488))
* Added SHA hashing algorithm ([#49](https://github.com/descope/descope-php/issues/49)) ([c6efbce](https://github.com/descope/descope-php/commit/c6efbce984f60ad8d70aac791192349c661f7d62))
* Debug logger ([#74](https://github.com/descope/descope-php/issues/74)) ([6223274](https://github.com/descope/descope-php/commit/62232743a6ca0d0ec862a142e64adf4ec22a7328))
* Proper Error Handling with SDK ([#85](https://github.com/descope/descope-php/issues/85)) ([d744475](https://github.com/descope/descope-php/commit/d74447514b0edb3addb379dc6b16d8c9081f6475))


### Bug Fixes

* **deps:** update dependency paragonie/constant_time_encoding to v2.8.2 ([#71](https://github.com/descope/descope-php/issues/71)) ([58dc914](https://github.com/descope/descope-php/commit/58dc9148a8e18949bc865c3ccf2fa2b748e1e502))
* Fixed Function Definitions and Access Modifiers ([#31](https://github.com/descope/descope-php/issues/31)) ([bf29968](https://github.com/descope/descope-php/commit/bf299683559aac3e641a5e3814345de2caf452aa))

## [0.5.0] - 2024-01-15

### Features

* Proper Error Handling with SDK
* NullCache fallback disables JWKS caching entirely when APCu unavailable

### Security

* Update dependency phpunit/phpunit to v9.6.33 (security fix)

### Chore

* Update actions/checkout to v6
* Update actions/checkout to v5
