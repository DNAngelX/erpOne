/** Grants must come from a verified backend contract or from an isolated fixture. */
export function can(grants: ReadonlySet<string> | undefined, permission: string) {
    return grants?.has(permission) === true
}
