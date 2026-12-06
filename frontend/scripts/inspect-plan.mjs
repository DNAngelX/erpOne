import { readFile } from 'node:fs/promises'
import path from 'node:path'

const [, , directory, pageId, ...selected] = process.argv
if (!directory || !pageId) {
    console.error('Usage: npm run plan:inspect -- /path/to/planning PAGE_ID [FUNCTION_ID ...]')
    process.exit(2)
}
const load = (file) => readFile(path.join(directory, 'frontend', file), 'utf8').then(JSON.parse)
const [pageFile, mapping, dependencyFile, unknownFile, navigationFile] = await Promise.all([
    load('pages.json'),
    load('api-mapping.json'),
    load('dependencies.json'),
    load('unknowns.json'),
    load('navigation.json'),
])
const page = pageFile.pages.find((entry) => entry.id === pageId)
const prerequisites = dependencyFile.pageDependencies.find((entry) => entry.pageId === pageId)
if (!page || !prerequisites || selected.some((id) => !page.functionIds.includes(id))) {
    throw new Error('Page or selected function is missing from the frontend plan')
}
const functions = mapping.features.filter(
    (feature) => feature.pageId === pageId && (!selected.length || selected.includes(feature.id)),
)
const operations = new Map(mapping.erpOperations.map((operation) => [operation.id, operation]))
const mirrored = new Set(mapping.integrationBaseline?.operationIds ?? [])
const unknowns = new Set([...prerequisites.openEvidenceIds, ...(page.unknownIds ?? [])])
const preview = {
    status: 'review-required',
    pageId,
    title: page.title,
    kind: page.kind,
    scope: page.scope ?? page.scopeStatus,
    releaseReadiness: page.releaseReadiness,
    expectedNativeSnapshot: mapping.integrationBaseline?.gitRevision,
    navigationIds: navigationFile.nodes.filter((node) => node.pageId === pageId).map((node) => node.id),
    packageIds: prerequisites.backendPackageIds,
    functions: functions.map((feature) => ({
        id: feature.id,
        ownerPackageId: feature.ownerPackageId,
        mappingStatus: feature.mappingStatus,
        gapProposalIds: feature.gapProposalIds,
        acceptanceCriteria: feature.acceptanceCriteria,
        declaredContracts: feature.requiredOperationIds.map((id) => ({
            id,
            kind: operations.get(id)?.contractKind,
            status: operations.get(id)?.status ?? 'unknown',
            presentInPlannedSnapshot: mirrored.has(id),
        })),
    })),
    openEvidence: unknownFile.unknowns
        .filter((item) => unknowns.has(item.id))
        .map(({ id, issue, verification }) => ({ id, issue, verification })),
}
console.log(JSON.stringify(preview, null, 2))
