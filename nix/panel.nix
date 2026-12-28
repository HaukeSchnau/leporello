# The panel: React 19 + Effect, built with Vite into a static bundle. Bun installs it, and Node runs
# its tools. `sdk` is the projects-sdk source, which holds the Bun fetcher and install hook.
{ pkgs, sdk }:
let
  inherit (pkgs) lib;
  fetchBunDeps = pkgs.callPackage "${sdk}/lib/fetch-bun-deps.nix" { };
  bunConfigHook = pkgs.callPackage "${sdk}/lib/bun-config-hook.nix" { };

  src = lib.fileset.toSource {
    root = ../panel;
    fileset = lib.fileset.unions [
      ../panel/bun.lock
      ../panel/bunfig.toml
      ../panel/index.html
      ../panel/package.json
      ../panel/playwright.config.ts
      ../panel/src
      ../panel/tests
      ../panel/tsconfig.json
      ../panel/vite.config.ts
    ];
  };

  # package.json overrides @napi-rs/canvas with a tiny package: pdfjs-dist wants it for Node alone, and it is
  # 30 MB for each of a dozen platforms.
  bunDeps = fetchBunDeps {
    pname = "leporello-panel";
    version = "0.0.0";
    # Only the manifests, so an edit to the code never fetches again.
    src = lib.fileset.toSource {
      root = ../panel;
      fileset = lib.fileset.unions [
        ../panel/bun.lock
        ../panel/bunfig.toml
        ../panel/package.json
      ];
    };
    # Every platform's optional builds, so every system shares one hash.
    os = "*";
    cpu = "*";
    hash = "sha256-43LjOVvnKsQETLn24YvpfiV0KN+diZ8x+9A53PLftRI=";
  };

  # Runs `script` in the panel's sources with node_modules installed.
  derivation =
    name: attrs:
    pkgs.stdenv.mkDerivation (
      {
        inherit name src bunDeps;
        nativeBuildInputs = [
          pkgs.nodejs
          bunConfigHook
        ]
        ++ attrs.nativeBuildInputs or [ ];
        dontFixup = true;
      }
      // removeAttrs attrs [ "nativeBuildInputs" ]
    );

  bundle = derivation "leporello-panel" {
    buildPhase = "bun run build";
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

  # Bun installs tsrs's glibc build, which loads glibc and libgcc from paths the build sandbox lacks.
  typecheck = derivation "leporello-panel-typecheck" {
    nativeBuildInputs = lib.optional pkgs.stdenv.hostPlatform.isLinux pkgs.autoPatchelfHook;
    buildInputs = lib.optional pkgs.stdenv.hostPlatform.isLinux pkgs.stdenv.cc.cc.lib;
    buildPhase = ''
      ${lib.optionalString pkgs.stdenv.hostPlatform.isLinux "autoPatchelf node_modules/@tsrs"}
      bun run typecheck
    '';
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
      # bunConfigHook installs node_modules in the directory the configure phase ends in.
      preConfigure = "cd panel";
      nativeBuildInputs = [ php ];
      PHP = lib.getExe php;
      PLAYWRIGHT_BROWSERS_PATH = pkgs.playwright-driver.browsers;
      PLAYWRIGHT_SKIP_VALIDATE_HOST_REQUIREMENTS = "true";
      # Chromium aborts on its first text without a fontconfig; the panel brings its own font.
      FONTCONFIG_FILE = pkgs.makeFontsConf { fontDirectories = [ pkgs.dejavu_fonts ]; };
      buildPhase = ''
        ln -s ${mcpClients}/node_modules ../tests/mcp-clients/node_modules
        cp -r ${bundle} dist
        # In memory, for the reason flake.nix gives.
        if [ -w /dev/shm ]; then export TMPDIR=/dev/shm; fi
        # Tower gives all its builds 5 GB together. Two of these runs with six browsers each took more, and tests died.
        bun run test:browser --workers=4
      '';
      installPhase = "touch $out";
    };
}
