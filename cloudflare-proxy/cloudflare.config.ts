export default ({ mode }: { mode: string }) => {
    const probe = mode === "probe";

    return {
        worker: {
            name: "fineartqr-proxy",
            entrypoint: "./worker.mjs",
            compatibilityDate: "2026-12-15",
            workersDev: probe,
            previewUrls: false,
            triggers: probe ? [] : [{
                type: "fetch",
                pattern: "fineartqr.davexis.com/*",
                zone: "davexis.com",
            }],
        },
    };
};
