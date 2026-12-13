<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { errorMessage } from '@/lib/api'
import { useSessionStore } from '@/stores/session'

const router = useRouter()
const route = useRoute()
const session = useSessionStore()
const queryClient = useQueryClient()

const username = ref('')
const password = ref('')
const remember = ref(false)
const busy = ref(false)
const error = ref<string | null>(null)

// Decorative parcel pattern behind the brand panel (seeded, so it never jumps).
let seed = 7
const rnd = () => ((seed = (seed * 9301 + 49297) % 233280), seed / 233280)
const pattern: string[] = []
for (let r = 0; r < 12; r++)
  for (let c = 0; c < 8; c++) {
    const x = c * 80 + rnd() * 10
    const y = r * 78 + rnd() * 10
    const w = 66 + rnd() * 12
    const h = 62 + rnd() * 10
    pattern.push(`M${x} ${y}L${x + w} ${y + rnd() * 8}L${x + w - rnd() * 8} ${y + h}L${x + rnd() * 6} ${y + h - rnd() * 6}Z`)
  }

async function submit() {
  busy.value = true
  error.value = null
  try {
    await session.signIn(username.value.trim(), password.value, remember.value)
    queryClient.clear() // never show data cached for a previous user
    const next = typeof route.query.next === 'string' && route.query.next.startsWith('/') ? route.query.next : '/dashboard'
    await router.push(next)
  } catch (e) {
    error.value = errorMessage(e, 'Sign-in failed. Try again.')
    password.value = ''
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="login">
    <div class="lbrand">
      <svg class="pat" preserveAspectRatio="xMidYMid slice" viewBox="0 0 620 900" aria-hidden="true">
        <path v-for="(d, i) in pattern" :key="i" :d="d" fill="none" stroke="#fff" />
      </svg>
      <div class="seal">{{ session.lguInitials }}</div>
      <small>REPUBLIC OF THE PHILIPPINES</small>
      <h1>eTaxMap</h1>
      <p class="lead">Land Use &amp; Management Information System (LUMIS)</p>
      <p>Digital tax mapping, parcel registry and real property assessment for local government units.</p>
      <ul>
        <li>Draw, split and merge parcels on the tax map</li>
        <li>Generate unique PINs per barangay and section</li>
        <li>FAAS and Tax Declarations from the approved SMV</li>
      </ul>
      <footer>eTaxMap LUMIS · for Philippine local government units</footer>
    </div>
    <div class="lside">
      <form class="card lcard" @submit.prevent="submit">
        <div>
          <h1>Sign in</h1>
          <div class="mute">Use your LGU-issued account. Your account decides which LGU you see.</div>
        </div>
        <label class="f">Username<input v-model="username" autocomplete="username" required /></label>
        <label class="f">Password<input v-model="password" type="password" autocomplete="current-password" required /></label>
        <div class="row">
          <label class="chk"><input v-model="remember" type="checkbox" /> Keep me signed in on this device</label>
        </div>
        <div v-if="error" class="lerr" role="alert">{{ error }}</div>
        <button class="btn p signin" :disabled="busy">{{ busy ? 'Signing in…' : 'Sign in' }}</button>
        <div class="note">
          <span>🔒</span>
          <span>This system holds personal information protected under RA 10173 (Data Privacy Act of 2012). All access and changes are logged.</span>
        </div>
      </form>
      <div class="mute small center">Forgot your password? Ask your LGU's system administrator to reset it.</div>
    </div>
  </section>
</template>

<style scoped>
.login { min-height: 100vh; display: grid; grid-template-columns: minmax(0, 5fr) minmax(0, 7fr); }
.lbrand {
  background: var(--navy);
  color: #fff;
  position: relative;
  overflow: hidden;
  padding: 72px 64px 40px;
  display: flex;
  flex-direction: column;
  gap: 18px;
  border-top: 6px solid var(--gold);
}
.pat { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0.08; }
.lbrand > :not(.pat) { position: relative; }
.lbrand .seal { width: 72px; height: 72px; font-size: 22px; }
.lbrand small { color: var(--gold); font-weight: 700; letter-spacing: 0.1em; font-size: 12px; }
.lbrand h1 { color: #fff; font-size: 52px; line-height: 1.05; }
.lbrand p { color: #b9c8dc; max-width: 440px; margin: 0; }
.lbrand .lead { font-size: 20px; color: #d6dfeb; }
.lbrand ul { list-style: none; padding: 0; margin: 8px 0 0; display: grid; gap: 12px; color: #d6dfeb; }
.lbrand li::before {
  content: '✓';
  display: inline-grid;
  place-items: center;
  width: 20px;
  height: 20px;
  border-radius: 50%;
  background: var(--navy2);
  margin-right: 10px;
  font-size: 11px;
}
.lbrand footer { margin-top: auto; color: #8ea3c0; font-size: 12px; }
.lside { display: grid; place-items: center; padding: 40px 20px; align-content: center; gap: 16px; }
.lcard { width: min(440px, 100%); padding: 36px; display: grid; gap: 18px; box-shadow: 0 8px 24px #0b2e5914; }
.row { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
.chk { display: flex; align-items: center; gap: 8px; font-size: 13px; }
.chk input { width: 18px; height: 18px; accent-color: var(--navy); }
.signin { min-height: 46px; }
.lerr { padding: 10px 12px; border-radius: 6px; background: var(--redBg); color: var(--red); font-size: 13px; }
.center { text-align: center; }
@media (max-width: 860px) {
  .login { grid-template-columns: 1fr; }
  .lbrand { padding: 40px 24px; }
  .lbrand h1 { font-size: 40px; }
}
</style>
