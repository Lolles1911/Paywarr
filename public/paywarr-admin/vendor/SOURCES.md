# Libraries of the Paywarr Admin Theme

Served from this folder, never from a CDN. `SHA256SUMS` is checked by the
tests and when the Docker image is built.

| File | Package | From | License |
|---|---|---|---|
| `gridstack.js` | gridstack 11.3.0 | `https://cdn.jsdelivr.net/npm/gridstack@11.3.0/dist/gridstack-all.js` | MIT (`licenses/gridstack.txt`) |
| `gridstack.css` | gridstack 11.3.0 | `https://cdn.jsdelivr.net/npm/gridstack@11.3.0/dist/gridstack.min.css` | MIT |
| `motion.js` | motion 12.23.24 | `https://cdn.jsdelivr.net/npm/motion@12.23.24/dist/motion.js` | MIT (`licenses/motion.txt`) |
| `echarts.js` | echarts 5.6.0 | `https://cdn.jsdelivr.net/npm/echarts@5.6.0/dist/echarts.min.js` | Apache-2.0 (`licenses/echarts.txt`) |
| `lucide.js` | lucide 0.468.0 | `https://cdn.jsdelivr.net/npm/lucide@0.468.0/dist/umd/lucide.min.js` | ISC (`licenses/lucide.txt`) |

To update one: download the new version from the same place, replace the
file, run `sha256sum gridstack.js gridstack.css motion.js echarts.js lucide.js > SHA256SUMS`
here and update the table.
