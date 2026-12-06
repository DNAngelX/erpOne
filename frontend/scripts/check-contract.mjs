import { createHash } from 'node:crypto'
import { readdir, readFile } from 'node:fs/promises'
import assert from 'node:assert/strict'
import { join } from 'node:path'

const at = (path) => new URL(path, import.meta.url)
const [snapshot, manifest] = await Promise.all([
    readFile(at('../contracts/native-v1.json')),
    readFile(at('../docs/planning-baseline.json'), 'utf8').then(JSON.parse),
])
assert.equal(
    createHash('sha256').update(snapshot).digest('hex'),
    manifest.nativeContract.sha256,
    'Native contract snapshot changed. Record its verified revision and checksum.',
)
const operations = new Set(manifest.delivery.flatMap((page) => page.operations))
const contract = JSON.parse(snapshot)
const used = new Set()
const src = at('../src/')
for (const file of await readdir(src, { recursive: true, withFileTypes: true })) {
    if (!file.isFile() || !/\.(ts|vue)$/.test(file.name) || file.name === 'generated.ts') continue
    const source = await readFile(join(file.parentPath, file.name), 'utf8')
    for (const [, method, path] of source.matchAll(
        /\bclient\.(GET|POST|DELETE|PUT|PATCH)\(\s*['"]([^'"]+)['"]/g,
    )) {
        const operation = contract.paths[path]?.[method.toLowerCase()]?.operationId
        assert(operations.has(operation), `Unreviewed operation ${method} ${path} in ${file.name}`)
        used.add(operation)
    }
}
assert.deepEqual(used, operations, 'Implementation and declared API operations must match.')
console.log(`Verified ${used.size} API bindings at ${manifest.nativeContract.revision.slice(0, 7)}.`)
