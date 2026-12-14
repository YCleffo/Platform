<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { codeLabel } from '@/shared/i18n/codeLabel';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import type { AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { operatorHttp, operatorIdentity } from './session';
import { useOperatorPreference } from './useOperatorPreference';
import {
  defaultCollectionPageSize,
  readCollectionPagination,
} from '@/shared/ui/data/collectionPreferences';

interface CatalogPrice {
  id?: string;
  currency: string;
  amount_minor: number;
  billing_period: string;
}
interface CatalogPlan {
  id: string;
  code: string;
  version: number;
  status: string;
  name: string;
  prices: CatalogPrice[];
  features: Record<string, unknown>;
}
interface PriceRow {
  currency: string;
  amount_minor: string | number;
  billing_period: string;
}
interface FeatureRow {
  code: string;
  value: string;
}
const { t } = useI18n();
const { value: localPage, ready: preferencesReady } = useOperatorPreference(
  () => (operatorIdentity.value?.catalog ? 'collections.operator.catalog.pagination' : undefined),
  readCollectionPagination,
);
const periodOptions = computed(() => [
  { value: 'month', label: t('catalog.period_month') },
  { value: 'year', label: t('catalog.period_year') },
  { value: 'one_time', label: t('catalog.period_one_time') },
]);
const plans = ref<CatalogPlan[]>([]);
const selected = ref<CatalogPlan | null>(null);
const creating = ref(false);
const editorOpen = ref(false);
const savedForm = ref('');
const busy = ref(false);
const loading = ref(false);
const loadError = ref('');
const mutationError = ref('');
const publishConfirmation = ref(false);
let loadVersion = 0;
const form = reactive({
  code: '',
  name: '',
  prices: [{ currency: 'RUB', amount_minor: '', billing_period: 'month' }] as PriceRow[],
  features: [] as FeatureRow[],
});
const canEdit = computed(() => creating.value || selected.value?.status === 'draft');
const canPublish = computed(() => selected.value?.status === 'draft');
const dirty = computed(() => canEdit.value && JSON.stringify(form) !== savedForm.value);

const planColumns = computed<AppDataTableColumn<CatalogPlan>[]>(() => [
  { key: 'name', label: t('operator.catalogEditor.name'), mobile: 'primary' },
  { key: 'code', label: t('operator.catalogEditor.code'), mono: true },
  { key: 'version', label: t('operator.catalogEditor.version'), align: 'end' },
  { key: 'status', label: t('operator.catalogEditor.statusHeading') },
]);

const planRowKey = (row: CatalogPlan): string => row.id;

function resetForm(): void {
  form.code = '';
  form.name = '';
  form.prices = [{ currency: 'RUB', amount_minor: '', billing_period: 'month' }];
  form.features = [];
}

function featureText(value: unknown): string {
  if (value === undefined) return '';
  if (typeof value === 'string') return value;
  return JSON.stringify(value);
}

function featureValue(value: string): unknown {
  const trimmed = value.trim();
  if (trimmed === 'true') return true;
  if (trimmed === 'false') return false;
  if (/^-?\d+$/.test(trimmed)) return Number(trimmed);
  if (trimmed.startsWith('{') || trimmed.startsWith('[')) {
    try {
      return JSON.parse(trimmed);
    } catch {
      throw new Error(t('operator.catalogEditor.invalidFeature'));
    }
  }
  return trimmed;
}

function pricesPayload(): CatalogPrice[] {
  return form.prices.map((price) => {
    if (String(price.amount_minor).trim() === '')
      throw new Error(t('operator.catalogEditor.invalidAmount'));
    const amount = Number(price.amount_minor);
    if (!Number.isSafeInteger(amount) || amount < 0) {
      throw new Error(t('operator.catalogEditor.invalidAmount'));
    }
    return {
      currency: price.currency.trim().toUpperCase(),
      amount_minor: amount,
      billing_period: price.billing_period,
    };
  });
}

function featuresPayload(): Record<string, unknown> {
  const result: Record<string, unknown> = {};
  for (const feature of form.features) {
    const code = feature.code.trim();
    if (code === '') continue;
    result[code] = featureValue(feature.value);
  }
  return result;
}

async function load(): Promise<void> {
  const identity = operatorIdentity.value;
  if (!identity?.catalog) return;
  const version = ++loadVersion;
  const isCurrent = () => version === loadVersion && operatorIdentity.value === identity;
  loading.value = true;
  loadError.value = '';
  try {
    const result = await operatorHttp.get<{ plans: CatalogPlan[] }>('/operator/catalog/plans', {
      retryTransient: false,
    });
    if (isCurrent()) plans.value = result.plans;
  } catch (e) {
    if (isCurrent()) loadError.value = resolveErrorMessage(e);
  } finally {
    if (isCurrent()) loading.value = false;
  }
}

function startCreate(): void {
  selected.value = null;
  creating.value = true;
  mutationError.value = '';
  resetForm();
  savedForm.value = JSON.stringify(form);
  editorOpen.value = true;
}

function startEdit(plan: CatalogPlan): void {
  selected.value = plan;
  creating.value = false;
  mutationError.value = '';
  form.code = plan.code;
  form.name = plan.name;
  form.prices = plan.prices.map((price) => ({
    currency: price.currency,
    amount_minor: String(price.amount_minor),
    billing_period: price.billing_period,
  }));
  form.features = Object.entries(plan.features).map(([code, value]) => ({
    code,
    value: featureText(value),
  }));
  savedForm.value = JSON.stringify(form);
  editorOpen.value = true;
}

async function save(): Promise<void> {
  if (!canEdit.value || busy.value) return;
  mutationError.value = '';
  let payload: Omit<CatalogPlan, 'id' | 'status' | 'version'>;
  try {
    payload = {
      code: form.code.trim().toLowerCase(),
      name: form.name.trim(),
      prices: pricesPayload(),
      features: featuresPayload(),
    };
  } catch (e) {
    mutationError.value = e instanceof Error ? e.message : resolveErrorMessage(e);
    return;
  }
  busy.value = true;
  try {
    const result =
      selected.value === null || creating.value
        ? await operatorHttp.post<{ plan: CatalogPlan }>('/operator/catalog/plans', payload, {
            retryTransient: false,
          })
        : await operatorHttp.request<{ plan: CatalogPlan }>(
            `/operator/catalog/plans/${selected.value.id}`,
            {
              method: 'PATCH',
              body: payload,
              retryTransient: false,
            },
          );
    await load();
    startEdit(result.plan);
  } catch (e) {
    mutationError.value = resolveErrorMessage(e);
  } finally {
    busy.value = false;
  }
}

async function publish(): Promise<void> {
  if (!canPublish.value || busy.value || selected.value === null) return;
  busy.value = true;
  mutationError.value = '';
  try {
    const result = await operatorHttp.post<{ plan: CatalogPlan }>(
      `/operator/catalog/plans/${selected.value.id}/publish`,
      {},
      { retryTransient: false },
    );
    await load();
    startEdit(result.plan);
  } catch (e) {
    mutationError.value = resolveErrorMessage(e);
  } finally {
    busy.value = false;
    publishConfirmation.value = false;
  }
}

async function newVersion(): Promise<void> {
  if (selected.value === null || busy.value) return;
  busy.value = true;
  mutationError.value = '';
  try {
    const result = await operatorHttp.post<{ plan: CatalogPlan }>(
      `/operator/catalog/plans/${selected.value.id}/versions`,
      {},
      { retryTransient: false },
    );
    await load();
    startEdit(result.plan);
  } catch (e) {
    mutationError.value = resolveErrorMessage(e);
  } finally {
    busy.value = false;
  }
}

function addPrice(): void {
  form.prices.push({ currency: 'RUB', amount_minor: '', billing_period: 'month' });
}
function removePrice(index: number): void {
  form.prices.splice(index, 1);
  if (form.prices.length === 0) addPrice();
}
function addFeature(): void {
  form.features.push({ code: '', value: '' });
}
function removeFeature(index: number): void {
  form.features.splice(index, 1);
}
function statusLabel(status: string): string {
  return codeLabel('operator.catalogEditor.status.' + status, status);
}
function statusVariant(status: string): 'neutral' | 'success' | 'danger' {
  if (status === 'published') return 'success';
  if (status === 'retired') return 'danger';
  return 'neutral';
}
onMounted(load);
</script>

<template>
  <AppPage
    class="catalog-editor"
    width="wide"
  >
    <template #header>
      <AppPageHeader :title="$t('operator.catalogEditor.title')" />
    </template>

    <AppPageSection v-if="!operatorIdentity?.catalog">
      <AppEmptyState
        :title="$t('operator.catalogEditor.permissionTitle')"
        :description="$t('operator.catalogEditor.permissionText')"
      >
        <AppButton
          leading-icon="login"
          variant="secondary"
          :to="{ name: 'operator-console' }"
        >
          {{ $t('operator.catalogEditor.signIn') }}
        </AppButton>
      </AppEmptyState>
    </AppPageSection>

    <template v-else>
      <AppPageSection>
        <AppDataTable
          mobile-layout="accordion"
          :columns="planColumns"
          :rows="plans"
          :row-key="planRowKey"
          :label="$t('operator.catalogEditor.plans')"
          :loading="loading || !preferencesReady"
          :error="loadError"
          :empty="$t('operator.catalogEditor.empty')"
          :refreshable="{ disabled: busy }"
          local-search
          :local-pagination="
            plans.length > defaultCollectionPageSize || plans.length > localPage.size
          "
          :local-page="localPage"
          @update:offset="localPage = { size: localPage.size, offset: $event }"
          @update:page-size="localPage = { size: $event, offset: 0 }"
          @retry="load"
        >
          <template #toolbar-actions>
            <AppButton
              leading-icon="plus"
              :disabled="busy"
              @click="startCreate"
            >
              {{ $t('operator.catalogEditor.newPlan') }}
            </AppButton>
          </template>
          <template #cell-code="{ row }">
            <code>{{ row.code }}</code>
          </template>
          <template #cell-status="{ row }">
            <AppBadge :variant="statusVariant(row.status)">
              {{ statusLabel(row.status) }}
            </AppBadge>
          </template>
          <template #actions="{ row }">
            <AppButton
              v-if="row.status === 'draft'"
              icon="pencil"
              :label="$t('operator.catalogEditor.edit')"
              variant="secondary"
              size="s"
              @click="startEdit(row)"
            />
            <AppButton
              v-else
              icon="eye"
              :label="$t('operator.catalogEditor.view')"
              variant="secondary"
              size="s"
              @click="startEdit(row)"
            />
          </template>
        </AppDataTable>
      </AppPageSection>

      <AppDialog
        v-model="editorOpen"
        size="l"
        :persistent="busy"
        :confirm-close="dirty"
        :title="
          creating
            ? $t('operator.catalogEditor.createTitle')
            : $t('operator.catalogEditor.editTitle')
        "
      >
        <div class="catalog-editor__form">
          <AppErrorState
            v-if="mutationError"
            :message="mutationError"
            kind="validation"
          />
          <p
            v-if="selected"
            class="catalog-editor__muted"
          >
            {{ selected.code }} · v{{ selected.version }} · {{ statusLabel(selected.status) }}
          </p>

          <AppInput
            id="catalog-code"
            v-model="form.code"
            :label="$t('operator.catalogEditor.code')"
            :disabled="busy || (selected !== null && !creating)"
            :hint="$t('operator.catalogEditor.codeHint')"
          />
          <AppInput
            id="catalog-name"
            v-model="form.name"
            :label="$t('operator.catalogEditor.name')"
            :disabled="!canEdit || busy"
            required
          />

          <fieldset
            class="catalog-editor__fieldset"
            :disabled="!canEdit || busy"
          >
            <legend>{{ $t('operator.catalogEditor.prices') }}</legend>
            <div
              v-for="(price, index) in form.prices"
              :key="index"
              class="catalog-editor__row"
            >
              <AppDropdown
                :id="`catalog-currency-${index}`"
                :model-value="price.currency"
                :label="$t('operator.catalogEditor.currency')"
                :options="[{ value: 'RUB', label: 'RUB' }]"
                show-label
                @update:model-value="price.currency = String($event)"
              />
              <AppInput
                :id="`catalog-amount-${index}`"
                v-model.number="price.amount_minor"
                :label="$t('operator.catalogEditor.amount')"
                inputmode="numeric"
                min="0"
                type="number"
              />
              <AppDropdown
                :id="`catalog-period-${index}`"
                :model-value="price.billing_period"
                :label="$t('operator.catalogEditor.period')"
                :options="periodOptions"
                show-label
                @update:model-value="price.billing_period = String($event)"
              />
              <AppButton
                icon="close"
                :label="$t('operator.catalogEditor.removePrice')"
                variant="secondary"
                size="s"
                :disabled="!canEdit || busy"
                @click="removePrice(index)"
              />
            </div>
            <p class="catalog-editor__hint">{{ $t('operator.catalogEditor.amountHint') }}</p>
            <AppButton
              variant="secondary"
              size="s"
              :disabled="!canEdit || busy"
              @click="addPrice"
            >
              {{ $t('operator.catalogEditor.addPrice') }}
            </AppButton>
          </fieldset>

          <fieldset
            class="catalog-editor__fieldset"
            :disabled="!canEdit || busy"
          >
            <legend>{{ $t('operator.catalogEditor.features') }}</legend>
            <div
              v-for="(feature, index) in form.features"
              :key="index"
              class="catalog-editor__row"
            >
              <AppInput
                :id="'catalog-feature-code-' + index"
                v-model="feature.code"
                :label="$t('operator.catalogEditor.featureCode')"
                :disabled="!canEdit || busy"
              />
              <AppInput
                :id="'catalog-feature-value-' + index"
                v-model="feature.value"
                :label="$t('operator.catalogEditor.featureValue')"
                :disabled="!canEdit || busy"
              />
              <AppButton
                icon="close"
                :label="$t('operator.catalogEditor.removeFeature')"
                variant="secondary"
                size="s"
                :disabled="!canEdit || busy"
                @click="removeFeature(index)"
              />
            </div>
            <p class="catalog-editor__hint">{{ $t('operator.catalogEditor.featuresHint') }}</p>
            <AppButton
              variant="secondary"
              size="s"
              :disabled="!canEdit || busy"
              @click="addFeature"
            >
              {{ $t('operator.catalogEditor.addFeature') }}
            </AppButton>
          </fieldset>
        </div>

        <template #footer>
          <AppButton
            leading-icon="check"
            v-if="canEdit"
            :loading="busy"
            @click="save"
          >
            {{ $t('operator.catalogEditor.save') }}
          </AppButton>
          <AppButton
            v-if="canPublish"
            :loading="busy"
            variant="secondary"
            @click="publishConfirmation = true"
          >
            {{ $t('operator.catalogEditor.publish') }}
          </AppButton>
          <AppButton
            v-if="selected && selected.status !== 'draft'"
            :loading="busy"
            variant="secondary"
            @click="newVersion"
          >
            {{ $t('operator.catalogEditor.newVersion') }}
          </AppButton>
        </template>
      </AppDialog>
    </template>
    <AppConfirmDialog
      v-model="publishConfirmation"
      :title="$t('operator.catalogEditor.publish')"
      :description="$t('operator.catalogEditor.publishConfirm')"
      :confirm-label="$t('operator.catalogEditor.publish')"
      :busy="busy"
      @confirm="publish"
    />
  </AppPage>
</template>

<style scoped>
.catalog-editor__form {
  display: grid;
  gap: var(--gap-blocks);
}

.catalog-editor__muted {
  margin: 0;
  color: var(--text-3);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.catalog-editor__fieldset {
  display: grid;
  gap: var(--space-8);
  margin: 0;
  padding: var(--space-12);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-card-s);
}

.catalog-editor__fieldset legend {
  padding: 0 var(--space-4);
  color: var(--text-1);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.catalog-editor__row {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr)) auto;
  gap: var(--space-8);
  align-items: end;
}

@media (max-width: 900px) {
  .catalog-editor__row {
    grid-template-columns: 1fr;
  }
}
</style>
