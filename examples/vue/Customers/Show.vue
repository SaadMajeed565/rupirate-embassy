<script setup>
import { useForm } from '@inertiajs/vue3'

// `negotiate` = server-resolved NYML payload (strings/lists/forms).
// Raw controller data arrives alongside it (customer, invoices).
// NYML strings are plain text, or link segments [{text}, {text, href}].
// Render with {{ }} — never v-html.
const props = defineProps({
  negotiate: Object,
  customer: Object,
  invoices: Array,
})

const form = useForm({ amount: '', method: 'cash' })
const payment = (props.embassy || props.negotiate).forms.payment
</script>

<template>
  <main>
    <h1>{{ negotiate.strings.title }}</h1>
    <p>{{ negotiate.strings.balance }}</p>

    <!-- string | segments: handle both -->
    <p v-if="typeof negotiate.strings.help === 'string'">
      {{ negotiate.strings.help }}
    </p>
    <p v-else>
      <template v-for="(seg, i) in negotiate.strings.help" :key="i">
        <a v-if="seg.href" :href="seg.href">{{ seg.text }}</a>
        <template v-else>{{ seg.text }}</template>
      </template>
    </p>

    <h2>{{ negotiate.lists.invoices.heading }}</h2>
    <ul>
      <li v-for="(item, i) in negotiate.lists.invoices.items" :key="i">{{ item }}</li>
    </ul>
    <p v-if="negotiate.lists.invoices.empty">{{ negotiate.lists.invoices.empty }}</p>

    <!-- Same form definition the agent gets; human side uses session CSRF
         via Inertia. No agent token is ever in human props. -->
    <h2>{{ negotiate.strings['payment.heading'] }}</h2>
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
