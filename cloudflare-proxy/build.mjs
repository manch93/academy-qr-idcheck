import { copyFile, mkdir, writeFile } from "node:fs/promises";
import projectConfig from "./cloudflare.config.ts";

const mode = process.argv[2] ?? "production";
if (!["production", "probe"].includes(mode)) {
    throw new Error("Expected production or probe mode");
}

const { worker: { entrypoint, ...worker } } = projectConfig({ mode });
const output = new URL(".cloudflare/output/v0/", import.meta.url);
const moduleDirectory = new URL("workers/default/bundle/", output);
const mainModule = "worker.mjs";

await mkdir(moduleDirectory, { recursive: true });
await copyFile(new URL(entrypoint, import.meta.url), new URL(mainModule, moduleDirectory));
await writeFile(new URL("config.json", output), JSON.stringify({ buildContext: { isPreview: false, mode } }));
await writeFile(new URL("workers/default/worker.config.json", output), JSON.stringify({
    ...worker,
    manifest: { type: "complete", mainModule, modules: { [mainModule]: { type: "esm" } } },
}));
