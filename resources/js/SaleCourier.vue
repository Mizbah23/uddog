<script setup>
import { onMounted, ref } from 'vue';
import { translate } from './localization';

const props = defineProps({ sale: Object, api: Function, money: Function, language: String });
const t = text => translate(text, props.language);
const shipment = ref(null);
const busy = ref(false);
const error = ref('');
const status = ref('');
const mode = ref('');
const form = ref({});
const path = `sales/${props.sale.id}/courier`;

async function load() {
  busy.value = true;
  error.value = '';
  try {
    shipment.value = await props.api(path);
    const { recipient_name, phone, address } = shipment.value;
    form.value = { recipient_name, phone, address, tracking_code: '' };
  } catch (exception) {
    error.value = exception.message;
  } finally {
    busy.value = false;
  }
}

async function submit(action) {
  if (busy.value) return;
  if (action === 'reset' && !confirm(t('Confirm you checked Steadfast and no shipment exists for this invoice.'))) return;
  busy.value = true;
  error.value = '';
  try {
    const body = action === 'book'
      ? { action, recipient_name: form.value.recipient_name, phone: form.value.phone, address: form.value.address }
      : { action, tracking_code: form.value.tracking_code };
    const result = await props.api(path, { method: 'POST', body });
    shipment.value.booking = result.booking;
    mode.value = '';
  } catch (exception) {
    error.value = exception.message;
  } finally {
    busy.value = false;
  }
}

async function checkStatus() {
  busy.value = true;
  error.value = '';
  try {
    const result = await props.api(`${path}/status`);
    status.value = result.delivery_status;
  } catch (exception) {
    error.value = exception.message;
  } finally {
    busy.value = false;
  }
}

onMounted(load);
</script>

<template>
  <section class="sale-courier" :aria-label="t('Steadfast shipment')">
    <h3>{{ t('Steadfast shipment') }}</h3>
    <p v-if="error" class="alert-box error" role="alert">{{ error }}</p>
    <button v-if="!shipment && !busy" class="btn-secondary-app small" type="button" @click="load">{{ t('Refresh') }}</button>
    <template v-if="shipment">
      <template v-if="shipment.booking?.tracking_code">
        <p><strong>{{ t('Steadfast tracking code') }}</strong> · {{ shipment.booking.tracking_code }}</p>
        <p v-if="status" role="status">{{ t('Steadfast delivery status') }} · <strong>{{ t(status === 'not_dispatched_yet' ? 'Not dispatched yet' : status.replaceAll('_', ' ')) }}</strong></p>
        <button class="btn-secondary-app small" type="button" :disabled="busy" @click="checkStatus">{{ t('Check Steadfast status') }}</button>
      </template>
      <a v-else-if="shipment.online_order" href="/ecommerce_orders">{{ t('Manage this shipment in Online Orders') }}</a>
      <template v-else>
        <p v-if="['review', 'booking'].includes(shipment.booking?.state)">
          {{ t('Check Steadfast for this invoice before retrying:') }} <strong>{{ shipment.booking.invoice }}</strong>
        </p>
        <p v-if="shipment.booking?.state === 'credentials_rejected'">{{ t('Steadfast rejected the credentials. Update courier settings before retrying.') }}</p>
        <p v-if="!shipment.enabled">{{ t('Enable booking in Online Orders to send a new shipment.') }}</p>
        <div class="shipment-actions">
          <button v-if="shipment.enabled && !['review', 'booking'].includes(shipment.booking?.state)" class="btn-primary-app small" type="button" :disabled="busy" @click="mode = 'book'">{{ t('Send to Steadfast') }}</button>
          <button class="btn-secondary-app small" type="button" :disabled="busy" @click="mode = 'link'">{{ t('Link existing shipment') }}</button>
          <button v-if="['review', 'booking'].includes(shipment.booking?.state)" class="btn-secondary-app small" type="button" :disabled="busy" @click="submit('reset')">{{ t('No booking found') }}</button>
        </div>
        <form v-if="mode" class="form-grid" @submit.prevent="submit(mode)">
          <template v-if="mode === 'book'">
            <label class="field"><span>{{ t('Recipient name') }}</span><input v-model.trim="form.recipient_name" required maxlength="100"></label>
            <label class="field"><span>{{ t('Phone') }}</span><input v-model.trim="form.phone" type="tel" required maxlength="24"></label>
            <label class="field span-2"><span>{{ t('Delivery address') }}</span><textarea v-model.trim="form.address" required maxlength="250" rows="2"></textarea></label>
            <p class="span-2">{{ t('Cash on delivery') }} · <strong>{{ money(shipment.cod_amount) }}</strong></p>
          </template>
          <label v-else class="field span-2"><span>{{ t('Steadfast tracking code') }}</span><input v-model.trim="form.tracking_code" required maxlength="100"></label>
          <div class="shipment-actions span-2">
            <button class="btn-primary-app small" type="submit" :disabled="busy">{{ t(mode === 'book' ? 'Confirm courier booking' : 'Save existing booking') }}</button>
            <button class="btn-secondary-app small" type="button" :disabled="busy" @click="mode = ''">{{ t('Cancel') }}</button>
          </div>
        </form>
      </template>
    </template>
  </section>
</template>

<style scoped>
.sale-courier { padding: 16px; display: grid; gap: 10px; }
.shipment-actions { display: flex; flex-wrap: wrap; gap: 8px; }
</style>
