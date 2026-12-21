# The panel: React 19 + Effect, built with Vite into a static bundle. pnpm installs, because nixpkgs
# fetches a pnpm lockfile as one fixed-output derivation whose hash is the same on every platform.
{ pkgs }:
let
  inherit (pkgs) lib;

  src = lib.fileset.toSource {
    root = ../panel;
    fileset = lib.fileset.unions [
      ../panel/index.html
      ../panel/package.json
      ../panel/playwright.config.ts
      ../panel/pnpm-lock.yaml
      ../panel/pnpm-workspace.yaml
      ../panel/src
      ../panel/tests
      ../panel/tsconfig.json
      ../panel/vite.config.ts
    ];
  };

  pnpmDeps = pkgs.fetchPnpmDeps {
    pname = "leporello-panel";
    version = "0.0.0";
    # Only the manifests, so an edit to the code never fetches again.
    src = lib.fileset.toSource {
      root = ../panel;
      fileset = lib.fileset.unions [
        ../panel/package.json
        ../panel/pnpm-lock.yaml
        ../panel/pnpm-workspace.yaml
      ];
    };
    fetcherVersion = 5;
    hash = "sha256-Iq4dKSi3VvSqZ+BeW7KptfyJpmM6nb9PJgL3oCY9t8U=";
  };

  # Runs `script` in the panel's sources with node_modules installed.
  derivation =
    name: attrs:
    pkgs.stdenv.mkDerivation (
      {
        inherit name src pnpmDeps;
        nativeBuildInputs = [
          pkgs.nodejs
          pkgs.pnpm
          pkgs.pnpmConfigHook
        ]
        ++ attrs.nativeBuildInputs or [ ];
        dontFixup = true;
      }
      // removeAttrs attrs [ "nativeBuildInputs" ]
    );

  bundle = derivation "leporello-panel" {
    buildPhase = "pnpm run build";
    installPhase = "cp -r dist $out";
  };
in
{
  inherit bundle;

  step =
    name: script:
    derivation "leporello-${name}" {
      buildPhase = script;
      installPhase = "touch $out";
    };

  # `tree` is the PHP package with its vendor/, as the PHP checks use it. The tests lay out the
  # fixture Site from it and serve it with `php`. `mcpClients` holds the official MCP client that
  # connects through the OAuth consent screen.
  browser =
    {
      tree,
      php,
      mcpClients,
    }:
    derivation "leporello-panel-browser" {
      src = pkgs.runCommand "leporello-panel-browser-src" { } ''
        cp -r ${tree} $out
        chmod -R u+w $out
        cp -r ${src} $out/panel
      '';
      pnpmRoot = "panel";
      nativeBuildInputs = [ php ];
      PHP = lib.getExe php;
      PLAYWRIGHT_BROWSERS_PATH = pkgs.playwright-driver.browsers;
      PLAYWRIGHT_SKIP_VALIDATE_HOST_REQUIREMENTS = "true";
      # Chromium aborts on its first text without a fontconfig; the panel brings its own font.
      FONTCONFIG_FILE = pkgs.makeFontsConf { fontDirectories = [ pkgs.dejavu_fonts ]; };
      buildPhase = ''
        ln -s ${mcpClients}/node_modules tests/mcp-clients/node_modules
        cp -r ${bundle} panel/dist
        cd panel
        pnpm run test:browser
      '';
      installPhase = "touch $out";
    };
}
