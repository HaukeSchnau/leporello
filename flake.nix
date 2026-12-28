{
  description = "Leporello, a flat-file PHP CMS";

  inputs.nixpkgs.url = "github:NixOS/nixpkgs/nixos-unstable";
  # Only its Bun fetcher and install hook, which nix/panel.nix and nix/mcp-clients.nix call.
  inputs.projects-sdk = {
    url = "github:HaukeSchnau/projects-sdk/v0.8.2";
    flake = false;
  };
  inputs.snowball = {
    url = "github:snowballstem/snowball/v3.1.1";
    flake = false;
  };
  # The sample vocabularies and their reference stems. The last commit before Snowball 3.1.1 was released.
  inputs.snowball-data = {
    url = "github:snowballstem/snowball-data/13803281da204fbd56be5b6f62d3efb98f4d74c2";
    flake = false;
  };

  outputs =
    {
      nixpkgs,
      projects-sdk,
      snowball,
      snowball-data,
      ...
    }:
    let
      systems = [
        "aarch64-darwin"
        "aarch64-linux"
        "x86_64-linux"
      ];
      forSystems = f: nixpkgs.lib.genAttrs systems (system: f nixpkgs.legacyPackages.${system});
      stemmersFor = pkgs: import ./nix/snowball.nix { inherit pkgs snowball; };
      searchClientFor = pkgs: import ./nix/search-client.nix { inherit pkgs snowball; };
      panelFor =
        pkgs:
        import ./nix/panel.nix {
          inherit pkgs;
          sdk = projects-sdk;
        };
    in
    {
      # The prebuilt panel that a Site serves under /panel/: index.html and assets/.
      packages = forSystems (pkgs: {
        panel = (panelFor pkgs).bundle;
      });

      apps = forSystems (pkgs: {
        generate-stemmers = {
          type = "app";
          program = "${(stemmersFor pkgs).generate}/bin/generate-stemmers";
          meta.description = "Regenerate the Snowball stemmers in src/ and js/";
        };
        generate-search-client = {
          type = "app";
          program = "${(searchClientFor pkgs).generate}/bin/generate-search-client";
          meta.description = "Rebuild js/search.min.js from js/search/";
        };
      });

      devShells = forSystems (pkgs: {
        default = pkgs.mkShellNoCC {
          packages = [
            pkgs.php83
            pkgs.php83Packages.composer
            pkgs.nodejs
            pkgs.bun
          ];
          SNOWBALL_DATA = snowball-data;
        };
        # What scripts/release-tag.sh runs, for main's release step (.calder/ci.ts).
        release = pkgs.mkShellNoCC {
          packages = [
            pkgs.git
            pkgs.jq
            pkgs.openssh
          ];
        };
      });

      # Calder runs each check as a step (.calder/ci.ts).
      checks = forSystems (
        pkgs:
        let
          inherit (pkgs) lib;
          # composer.json's floor. phpunit-php86 tracks the newest PHP nixpkgs ships; move it when a newer one lands.
          floor = pkgs.php83;
          composer = floor.packages.composer;
          stemmers = stemmersFor pkgs;
          panel = panelFor pkgs;

          src = lib.fileset.toSource {
            root = ./.;
            fileset = lib.fileset.unions [
              ./bin
              ./js
              ./migrations
              ./scripts/phpunit.sh
              ./skeleton
              ./src
              ./starter
              ./tests
              ./webspace
              ./composer.json
              ./composer.lock
              ./phpstan.neon.dist
              ./phpunit.xml.dist
            ];
          };

          vendor = floor.mkComposerVendor {
            pname = "leporello";
            version = "0.0.0";
            inherit src;
            composerNoDev = false;
            vendorHash = "sha256-Eiu2shTzVQJpKn5lD9EYZpWAvF56KphieaRX5Ef/e9s=";
          };

          # The sources with the dev dependencies and Composer's autoloader, as `composer install` leaves them.
          tree =
            pkgs.runCommand "leporello-tree"
              {
                nativeBuildInputs = [
                  floor
                  composer
                ];
              }
              ''
                cp -r ${src} $out
                chmod -R u+w $out
                cp -r ${vendor}/vendor $out/vendor
                chmod -R u+w $out/vendor
                cd $out
                HOME=$TMPDIR COMPOSER_ROOT_VERSION=0.0.0 composer dump-autoload --no-interaction --quiet
              '';

          mcpClients = import ./nix/mcp-clients.nix {
            inherit pkgs;
            sdk = projects-sdk;
          };
          # ImageTest runs the image pipeline on the PHPs a host may have besides the default one:
          # Imagick without GD, and PHP's bundled GD without WebP.
          withoutGd = enabled: builtins.filter (e: e.extensionName != "gd") enabled;
          phpImagick = floor.withExtensions ({ enabled, all }: withoutGd enabled ++ [ all.imagick ]);
          phpGdNoWebp = floor.withExtensions (
            { enabled, all }:
            withoutGd enabled
            ++ [
              (all.gd.overrideAttrs (old: {
                configureFlags = [
                  "--enable-gd"
                  "--with-jpeg"
                ];
                buildInputs = [
                  pkgs.zlib
                  pkgs.libjpeg
                  pkgs.libpng
                ];
                nativeBuildInputs = (old.nativeBuildInputs or [ ]) ++ [ pkgs.pkg-config ];
              }))
            ]
          );
          # SearchClientTest builds the search index on a host without intl.
          phpNoIntl = floor.withExtensions (
            { enabled, ... }: builtins.filter (e: e.extensionName != "intl") enabled
          );
          # DeployTest's SFTP server runs as the build user, which has no PAM, so sshd must check a
          # password itself. Nixpkgs' sshd leaves passwords to PAM, so this one is built without it.
          sshd = pkgs.openssh.override {
            withPAM = false;
            linkOpenssl = false;
          };
          # DoctorTest preloads this into PHP-FPM, so flock succeeds without excluding, as on a host
          # whose file system does not lock across web nodes.
          noFlock = pkgs.runCommandCC "leporello-noflock" { } ''
            mkdir -p $out/lib
            $CC -shared -fPIC -O2 -o $out/lib/libnoflock.so ${./tests/fixtures/hosts/noflock.c}
          '';
          phpunit = ''
            ln -s ${mcpClients}/node_modules tests/mcp-clients/node_modules
            export LEPORELLO_TEST_MCP_CLIENTS=required
            export LEPORELLO_TEST_PHP_IMAGICK=${phpImagick}/bin/php
            export LEPORELLO_TEST_PHP_GD_NO_WEBP=${phpGdNoWebp}/bin/php
            export LEPORELLO_TEST_IMAGE_PHPS=required
            export LEPORELLO_TEST_PHP_NO_INTL=${phpNoIntl}/bin/php
            # StaticHostTest serves the Export from Python's file server, which runs no PHP.
            export LEPORELLO_TEST_PYTHON=${pkgs.python3}/bin/python3
            PHPUNIT_JOBS=$NIX_BUILD_CORES bash scripts/phpunit.sh --exclude-group apache --exclude-group nginx --exclude-group release
          '';

          # The tests save thousands of small files with fsync, as a live Site must. On disk that makes every
          # other service of the CI machine wait for its commits, so their folders sit in memory.
          inMemory = "if [ -w /dev/shm ]; then export TMPDIR=/dev/shm; fi";

          check =
            name: php: script:
            pkgs.runCommand "leporello-${name}"
              {
                nativeBuildInputs = [
                  php
                  composer
                  # StemmerTest runs the JS stemmer, and SearchClientTest the search client.
                  pkgs.nodejs
                ]
                # PageChangeTest's crash sweep kills Publish at each write syscall through strace.
                ++ lib.optional pkgs.stdenv.hostPlatform.isLinux pkgs.strace;
                SNOWBALL_DATA = snowball-data;
              }
              ''
                cp -r ${tree} work
                chmod -R u+w work
                cd work
                export HOME=$TMPDIR COMPOSER_ROOT_VERSION=0.0.0
                ${inMemory}
                ${script}
                touch $out
              '';
        in
        rec {
          composer-validate = check "composer-validate" floor "composer validate --strict --no-interaction";
          php-lint = check "php-lint" floor ''
            find bin migrations src tests webspace -type f \( -name '*.php' -o -path bin/leporello \) -print0 \
              | xargs -0 -n1 php -l
          '';
          # PHP's default 128 MB is too little for a PHPStan worker at level max once the code base grows.
          phpstan = check "phpstan" floor "php vendor/phpstan/phpstan/phpstan analyse --no-progress --memory-limit=512M";
          phpunit-php83 = check "phpunit-php83" pkgs.php83 phpunit;
          phpunit-php86 = check "phpunit-php86" pkgs.php86 phpunit;
          # Every test that depends on .htaccess, against Apache with mod_rewrite and PHP-FPM from the floor PHP,
          # and the tests that show nginx, which ignores .htaccess. The wake-up tests fake the clock with libfaketime,
          # the doctor check's tests simulate broken hosts, and the deploy and backup tests use a real SFTP server.
          phpunit-apache = check "phpunit-apache" floor ''
            export LEPORELLO_TEST_HTTPD=${pkgs.apacheHttpd}/bin/httpd
            export LEPORELLO_TEST_NGINX=${pkgs.nginx}/bin/nginx
            export LEPORELLO_TEST_FAKETIME=${pkgs.libfaketime}/lib/libfaketimeMT.so.1
            export LEPORELLO_TEST_NOFLOCK=${noFlock}/lib/libnoflock.so
            export LEPORELLO_TEST_SSHD=${sshd}/bin/sshd
            export LEPORELLO_TEST_NSS_WRAPPER=${pkgs.nss_wrapper}/lib/libnss_wrapper.so
            # A Deploy runs sftp, and names its release by the git commit. The nightly backup also runs restic.
            export PATH=${sshd}/bin:${pkgs.git}/bin:${pkgs.restic}/bin:$PATH
            # The sandbox has no zoneinfo, and without it glibc runs Apache in UTC whatever TZ says.
            export TZDIR=${pkgs.tzdata}/share/zoneinfo
            PHPUNIT_JOBS=$NIX_BUILD_CORES bash scripts/phpunit.sh --group apache --group nginx --fail-on-skipped
          '';
          # The same on a stand-in for a shared host whose rules run through suexec (tests/ApacheWebspace.php).
          phpunit-apache-suexec = phpunit-apache.overrideAttrs {
            name = "leporello-phpunit-apache-suexec";
            LEPORELLO_TEST_HOST = "suexec";
          };
          # The release tag scripts/release-tag.sh pushes, against local bare repositories, and a fresh Site
          # that installs it with Composer. The tests commit the whole repository, as main holds it.
          release-tag = check "release-tag" floor ''
            cp -r ${./.}/. .
            chmod -R u+w .
            export LEPORELLO_TEST_PANEL=${panel.bundle}
            export PATH=${pkgs.git}/bin:${pkgs.jq}/bin:$PATH
            php vendor/phpunit/phpunit/phpunit --group release --fail-on-skipped
          '';
          stemmers-generated = stemmers.check src;
          search-client-built = (searchClientFor pkgs).check src;
          panel-typecheck = panel.typecheck;
          # Reasons.test.ts holds the panel's German words against the reasons these files give.
          panel-test = panel.step "panel-test" ''
            mkdir ../src
            ln -s ${./src/Schema} ../src/Schema
            bun run test
          '';
          # Seam 3: the built bundle in Chromium, against the fixture Site on PHP's built-in server.
          panel-browser = panel.browser {
            inherit tree mcpClients;
            php = floor;
          };
        }
      );
    };
}
