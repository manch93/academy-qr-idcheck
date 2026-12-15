# Academy QR public hostname

The Worker serves `fineartqr.davexis.com` from `https://fineart.gt.tc`. It passes the path, query, and method through to the PHP application. The origin remains responsible for card data, photos, sign-in, and request validation. Keep this Worker folder separate from the PHP hosting upload.

With Node.js 24 and `cf` 0.15, run `node build.mjs probe` then `cf deploy --prebuilt --mode probe` from this folder to deploy a test endpoint. Run `node build.mjs` then `cf deploy --prebuilt --mode production` for production. The public route is scoped to `fineartqr.davexis.com/*` and requires a proxied DNS record for that hostname in Cloudflare. The production configuration disables the test endpoint.

After deployment, check a known QR URL, its photo, a missing-card response, and the admin location in a regular browser. InfinityFree runs its own browser verification, so a command-line fetch alone does not establish that the verification page works.
