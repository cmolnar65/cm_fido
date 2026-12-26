# Native AX/IP service

This directory is reserved for the standalone C++ AX/IP service. The service
source, CMake project, and native tests will live here. The PHP plugin package
continues to be built by `scripts/build-plugin.sh`; that script copies only
the known PHP runtime trees and does not include this directory.

The Debian build entry point is `scripts/build-axip-deb.sh`. It fast-forwards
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
