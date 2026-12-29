import type { ResourceCapabilities } from './types'

const SUPPORTED_OFFICE_COMMAND_RE = /^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*@(?:1|2)$/

/**
 * Resolve actionable commands from server capabilities.
 * When `supported` is provided, only exact command versions present in `supported` are offered.
 * Otherwise, any valid Office SDK v1/v2 versioned domain command (`domain.action@1` / `@2`)
 * advertised by the server is accepted without hardcoding adapter command lists.
 */
export function availableCommands(caps: ResourceCapabilities, supported?: readonly string[]): string[] {
  if (
    caps.version !== 1 || caps.read_only || caps.unavailable_reason
    || (caps.write_mode !== undefined && !['snapshot', 'journal'].includes(caps.write_mode))
    || (caps.approval !== undefined && !['human', 'automatic'].includes(caps.approval))
    || !Array.isArray(caps.operations) || !caps.operations.includes('office.prepare')
    || !Array.isArray(caps.commands)
  ) {
    return []
  }
  if (supported !== undefined) {
    return caps.commands.filter((name) => supported.includes(name))
  }
  return caps.commands.filter((name) => typeof name === 'string' && SUPPORTED_OFFICE_COMMAND_RE.test(name))
}

/** Deterministic cache key bound to capability shape, resource type/mode, and sorted entries. */
export function catalogFingerprint(caps: ResourceCapabilities, policyRevision = ''): string {
  const selectors = Array.isArray(caps.selectors) ? [...new Set(caps.selectors)].sort() : []
  const commands = Array.isArray(caps.commands) ? [...new Set(caps.commands)].sort() : []
  const operations = Array.isArray(caps.operations) ? [...new Set(caps.operations)].sort() : []
  return JSON.stringify({
    version: caps.version,
    resource_type: caps.resource_type,
    write_mode: caps.write_mode,
    read_only: caps.read_only,
    policy_revision: policyRevision,
    selectors,
    commands,
    operations,
  })
}
