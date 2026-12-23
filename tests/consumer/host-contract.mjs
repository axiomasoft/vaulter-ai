import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const root = resolve(import.meta.dirname, '..', '..')
const moduleContract = JSON.parse(readFileSync(resolve(root, 'contracts/host/v1/module.json'), 'utf8'))
const fixture = JSON.parse(readFileSync(resolve(root, 'tests/Fixtures/host-capabilities.json'), 'utf8'))

// 1. Validate module contract declaration
assert.equal(moduleContract.schema, 'vaulter-host-module-v1')
assert.equal(moduleContract.module, 'vaulter-ai')
assert.equal(moduleContract.card, 'AI01')
assert.equal(moduleContract.capabilities.per_resource_discovery, true)
assert.equal(moduleContract.capabilities.catalog_versioning, true)
assert.equal(moduleContract.capabilities.mandate_filtering, true)
assert.ok(moduleContract.required_ports.length >= 3, 'minimal required ports must be declared')
assert.ok(moduleContract.optional_providers.length >= 1, 'optional providers must be declared')
assert.deepEqual(moduleContract.cache_key_dimensions, [
  'tenantId',
  'effectiveSubject',
  'policyRevision',
  'write_mode',
  'resource_type',
])

// 2. Simulate installation with minimal ports (no optional providers)
function resolveCapabilities(resource, profile, mandate = null) {
  if (resource.write_mode === 'read_only') {
    return {
      version: 1,
      resource_id: resource.resource_id,
      resource_type: resource.resource_type,
      write_mode: 'read_only',
      read_only: true,
      unavailable_reason: 'read_only',
      commands: [],
      operations: ['office.read', 'office.status', 'office.verify'].filter(
        (op) => !mandate || mandate.allowed_operations.includes(op),
      ),
    }
  }
  const hasEdit = resource.permissions.includes('edit')
  const hasComment = resource.permissions.includes('comment')
  const commands = profile.commands.filter((cmd) => {
    if (cmd.startsWith('sheet.') && resource.resource_type !== 'sheet') return false
    if (cmd === 'text.replace_exact@1') return hasEdit && resource.write_mode !== 'journal'
    if (cmd === 'text.add_comment@1') return hasComment || hasEdit
    return false
  })
  const readOnly = commands.length === 0
  const operations = readOnly
    ? ['office.read', 'office.status', 'office.verify']
    : ['office.read', 'office.describe', 'office.prepare', 'office.commit', 'office.status', 'office.verify']
  return {
    version: 1,
    resource_id: resource.resource_id,
    resource_type: resource.resource_type,
    write_mode: readOnly ? 'read_only' : resource.write_mode,
    read_only: readOnly,
    ...(readOnly ? { unavailable_reason: 'permission_required' } : {}),
    commands,
    operations: operations.filter((op) => !mandate || mandate.allowed_operations.includes(op)),
  }
}

// 3. Verify D1/D2 non-union in both orders
for (const order of fixture.orders) {
  const byId = Object.fromEntries(order.map((id) => [id, resolveCapabilities(fixture.resources[id], fixture.profile)]))
  assert.deepEqual(byId.D1.commands, fixture.resources.D1.expected.commands)
  assert.equal(byId.D1.operations.includes('office.prepare'), true)
  assert.deepEqual(byId.D2.commands, [])
  assert.equal(byId.D2.read_only, true)
  assert.equal(byId.D2.operations.includes('office.prepare'), false)
}

// 4. Verify context switch (stale role change)
const rev1 = resolveCapabilities(fixture.resources.D1, fixture.profile)
const rev2 = resolveCapabilities({ ...fixture.resources.D1, permissions: ['view'] }, { ...fixture.profile, revision: 'rev-2' })
assert.equal(rev1.read_only, false)
assert.equal(rev2.read_only, true)
assert.deepEqual(rev2.commands, [])

// 5. Verify RunMandate restriction
const mandateCase = fixture.cases.find((c) => c.id === 'run_mandate_restricted')
const mandated = resolveCapabilities(fixture.resources.D1, fixture.profile, mandateCase)
assert.deepEqual(mandated.operations, mandateCase.allowed_operations)
for (const denied of mandateCase.denied_operations) {
  assert.equal(mandated.operations.includes(denied), false)
}

console.log('host-contract.mjs: OK')
