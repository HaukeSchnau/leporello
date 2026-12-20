{
  description = "Leporello, a flat-file PHP CMS";

  inputs.nixpkgs.url = "github:NixOS/nixpkgs/nixos-unstable";

  outputs =
    { nixpkgs, ... }:
    let
      systems = [
        "aarch64-darwin"
        "aarch64-linux"
        "x86_64-linux"
      ];
      forSystems = f: nixpkgs.lib.genAttrs systems (system: f nixpkgs.legacyPackages.${system});
    in
    {
      devShells = forSystems (pkgs: {
        default = pkgs.mkShellNoCC {
          packages = [
            pkgs.php83
            pkgs.php83Packages.composer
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

          src = lib.fileset.toSource {
            root = ./.;
            fileset = lib.fileset.unions [
              ./bin
              ./src
              ./tests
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
            vendorHash = "sha256-pb37/eogMIGjm/PiJVLlN2XBIKC00KabOhX+dddlTkc=";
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

          check =
            name: php: script:
            pkgs.runCommand "leporello-${name}"
              {
                nativeBuildInputs = [
                  php
                  composer
                ];
              }
              ''
                cp -r ${tree} work
                chmod -R u+w work
                cd work
                export HOME=$TMPDIR COMPOSER_ROOT_VERSION=0.0.0
                ${script}
                touch $out
              '';
        in
        {
          composer-validate = check "composer-validate" floor "composer validate --strict --no-interaction";
          php-lint = check "php-lint" floor ''
            find bin src tests -type f \( -name '*.php' -o -path bin/leporello \) -print0 \
              | xargs -0 -n1 php -l
          '';
          phpstan = check "phpstan" floor "php vendor/phpstan/phpstan/phpstan analyse --no-progress";
          phpunit-php83 = check "phpunit-php83" pkgs.php83 "php vendor/phpunit/phpunit/phpunit";
          phpunit-php86 = check "phpunit-php86" pkgs.php86 "php vendor/phpunit/phpunit/phpunit";
        }
      );
    };
}
