# The official MCP clients that McpClientTest and the panel's OAuth test run, installed by Bun from
# tests/mcp-clients/bun.lock. `sdk` is the projects-sdk source, as in nix/panel.nix.
{ pkgs, sdk }:
let
  inherit (pkgs) lib;
  fetchBunDeps = pkgs.callPackage "${sdk}/lib/fetch-bun-deps.nix" { };
  bunConfigHook = pkgs.callPackage "${sdk}/lib/bun-config-hook.nix" { };

  bunDeps = fetchBunDeps {
    pname = "leporello-mcp-clients";
    version = "0.0.0";
    src = lib.fileset.toSource {
      root = ../tests/mcp-clients;
      fileset = lib.fileset.unions [
        ../tests/mcp-clients/bun.lock
        ../tests/mcp-clients/bunfig.toml
        ../tests/mcp-clients/package.json
      ];
    };
    # Every platform's optional builds, so every system shares one hash.
    os = "*";
    cpu = "*";
    hash = "sha256-KlPsD24oMVtI1KR3LRQVSA8Pobcfm3Bw2xsj/F4WX/A=";
  };
in
pkgs.stdenv.mkDerivation {
  name = "leporello-mcp-clients";
  inherit (bunDeps) src;
  inherit bunDeps;
  nativeBuildInputs = [
    pkgs.nodejs
    bunConfigHook
  ];
  dontBuild = true;
  installPhase = "mkdir $out && cp -r node_modules $out/";
  dontFixup = true;
}
