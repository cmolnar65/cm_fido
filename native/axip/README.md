# Native AX/IP service

This directory holds the packaging notes for the planned standalone C++ AX/IP
service. The service source, CMake project and native tests are on hold. The
Anything Goes BBS 0.6.1 plugin uses the existing PHP AX/IP worker, and
`scripts/build-plugin.sh` packages the PHP runtime.

The Debian build scaffold is `scripts/build-axip-deb.sh`. It requires the future CMake project to produce a package. The script fast-forwards
the local `develop` branch from `origin/develop`, configures and builds this
CMake project, then creates and verifies a Debian package named
`cm-fido-axip-worker`.

## Debian versioning

The packaging script requires an explicit `PACKAGE_VERSION`, following the
same pattern as JS8Modem's `scripts/build-package.sh`. For development builds,
use a Debian version that sorts higher than the last package installed on the
target, for example:

```sh
PACKAGE_VERSION=0.1.0+git202612261530.gabcdef123456 ./scripts/build-axip-deb.sh
```

Use the actual UTC build time and current commit ID. The script rejects a
version that is not greater than the installed package version on the build
host or any matching package already in `dist/`. It cannot inspect another
machine's installed package; keep the version sequence monotonic across
development and release builds.

The build script is scaffolding until this directory has a `CMakeLists.txt`
that defines the native worker and CPack metadata. It fails with a direct
message if that project is not present. No C++ worker is implemented by this
scaffold.
