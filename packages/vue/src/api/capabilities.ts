import type { ResourceCapabilities } from './types'

const knownCommands = [
  'text.replace_exact@1', 'text.insert_block@1', 'text.delete_block@1', 'text.add_comment@1',
  'sheet.fill_formula@1', 'sheet.fill_formula@2',
]

/** Only offer exact versions supported on both sides. Reading is independent of draft support. */
export function availableCommands(caps: ResourceCapabilities, supported: readonly string[] = knownCommands): string[] {
  if (
    caps.version !== 1 || caps.read_only || caps.unavailable_reason
    || (caps.write_mode !== undefined && !['snapshot', 'journal'].includes(caps.write_mode))
    || (caps.approval !== undefined && !['human', 'automatic'].includes(caps.approval))
    || !Array.isArray(caps.operations) || !caps.operations.includes('office.prepare')
    || !Array.isArray(caps.commands)
  ) {
    return []
  }
  return caps.commands.filter((name) => supported.includes(name))
}
