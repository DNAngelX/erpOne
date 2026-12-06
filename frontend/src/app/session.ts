import { defineStore } from 'pinia'
import { computed, shallowRef } from 'vue'
import { authHeaders, currentIdentity, issueToken, revokeToken } from '../api/client'
import type { Credentials, Identity, Session } from '../api/client'
import { ApiError } from '../api/errors'
import { queryClient } from './query'

export const useSession = defineStore('session', () => {
    const session = shallowRef<Session>()
    const identity = shallowRef<Identity>()
    const tenantId = computed(() => identity.value?.tenant_id)
    const userScope = computed(() =>
        identity.value ? `${identity.value.tenant_id}:${identity.value.id}` : undefined,
    )
    let generation = 0
    let expiry: ReturnType<typeof setTimeout> | undefined

    function clear() {
        generation++
        clearTimeout(expiry)
        session.value = undefined
        identity.value = undefined
        queryClient.clear()
    }

    async function signIn(credentials: Credentials) {
        if (session.value) await signOut()
        const attempt = ++generation
        const token = await issueToken(credentials)
        const candidate = {
            token: token.token,
            tenantId: credentials.tenant_id.trim().toLowerCase(),
            expiresAt: token.expires_at,
        }
        try {
            const confirmed = await currentIdentity(candidate)
            const lifetime = Date.parse(candidate.expiresAt) - Date.now()
            if (
                attempt !== generation ||
                !Number.isFinite(lifetime) ||
                lifetime <= 0 ||
                confirmed.tenant_id !== candidate.tenantId ||
                !Number.isSafeInteger(confirmed.id)
            ) {
                throw new ApiError(401, 'invalid_session')
            }
            queryClient.clear()
            session.value = candidate
            identity.value = confirmed
            expiry = setTimeout(clear, Math.min(lifetime, 2_147_483_647))
        } catch (error) {
            await revokeToken(candidate).catch(() => undefined)
            throw error
        }
    }

    async function signOut() {
        const active = session.value
        clear()
        if (active) {
            try {
                await revokeToken(active)
            } catch (error) {
                if (!(error instanceof ApiError && error.status === 401)) throw error
            }
        }
    }

    async function request<T>(run: (headers: ReturnType<typeof authHeaders>) => Promise<T>) {
        const active = session.value
        if (!active || Date.parse(active.expiresAt) <= Date.now()) {
            if (active) clear()
            throw new ApiError(401, 'expired_session')
        }
        const started = generation
        try {
            const result = await run(authHeaders(active))
            if (started !== generation) throw new DOMException('Session changed', 'AbortError')
            return result
        } catch (error) {
            if (started === generation && error instanceof ApiError && error.status === 401) clear()
            throw error
        }
    }

    return { identity, tenantId, userScope, signIn, signOut, request }
})
