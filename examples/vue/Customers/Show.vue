<script setup>
import { useForm } from '@inertiajs/vue3'

// `embassy` = server-resolved NYML payload (strings/lists/forms), present
// when the controller returns Embassy::page(...). With the middleware-first
// flow (Embassy::provide + Inertia::render) there is no embassy prop and
// the component renders the raw props directly.
// Raw controller data arrives alongside it (customer, invoices).
// NYML strings are plain text, or link segments [{text}, {text, href}].
// Render with {{ }} — never v-html.
const props = defineProps({
  embassy: Object,
  customer: Object,
  invoices: Array,
})

const form = useForm({ amount: '', method: 'cash' })
const payment = props.embassy.forms.payment
</script>

<template>
  <main>
    <h1>{{ embassy.strings.title }}</h1>
    <p>{{ embassy.strings.balance }}</p>

    <!-- string | segments: handle both -->
    <p v-if="typeof embassy.strings.help === 'string'">
      {{ embassy.strings.help }}
    </p>
    <p v-else>
      <template v-for="(seg, i) in embassy.strings.help" :key="i">
        <a v-if="seg.href" :href="seg.href">{{ seg.text }}</a>
        <template v-else>{{ seg.text }}</template>
      </template>
    </p>

    <h2>{{ embassy.lists.invoices.heading }}</h2>
    <ul>
      <li v-for="(item, i) in embassy.lists.invoices.items" :key="i">{{ item }}</li>
    </ul>
    <p v-if="embassy.lists.invoices.empty">{{ embassy.lists.invoices.empty }}</p>

    <!-- Same form definition the agent gets; human side uses session CSRF
         via Inertia. No agent token is ever in human props. -->
    <h2>{{ embassy.strings['payment.heading'] }}</h2>
    <form @submit.prevent="form.post(payment.url)">
      <label>
        {{ payment.fields[0].label }}
        <input v-model="form.amount" type="number" required />
      </label>
      <label>
        {{ payment.fields[1].label }}
        <select v-model="form.method">
          <option v-for="opt in payment.fields[1].options" :key="opt.value" :value="opt.value">
            {{ opt.label }}
          </option>
        </select>
      </label>
      <button type="submit" :disabled="form.processing">{{ payment.submit }}</button>
    </form>
  </main>
</template>
