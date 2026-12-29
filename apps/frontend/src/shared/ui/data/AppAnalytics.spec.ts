import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { describe, expect, it } from 'vitest';
import en from '@/shared/i18n/messages/en';
import AppBarChart from './AppBarChart.vue';
import AppCapacityMeter from './AppCapacityMeter.vue';
import AppMetricCard from './AppMetricCard.vue';
import AppTimeSeries from './AppTimeSeries.vue';

const global = { plugins: [createI18n({ legacy: false, locale: 'en', messages: { en } })] };

describe('shared analytics surfaces', () => {
  it('keeps independently formatted metric readings in their original order', () => {
    const wrapper = mount(AppMetricCard, {
      props: { label: 'Paid', value: ['€0.00', '₽33.33', '$22.22'], description: '3 payments' },
      global,
    });
    expect(wrapper.findAll('.app-metric-card__value').map((item) => item.text())).toEqual([
      '€0.00',
      '₽33.33',
      '$22.22',
    ]);
    expect(wrapper.text()).toContain('3 payments');
  });

  it('uses the maximum or the explicit total according to the chart contract', async () => {
    const wrapper = mount(AppBarChart, {
      props: {
        label: 'Counts',
        rows: [
          { key: 'a', label: 'A', value: 30 },
          { key: 'b', label: 'B', value: 10 },
          { key: 'c', label: 'C' },
        ],
      },
      global,
    });
    expect(wrapper.findAll('.app-bar-chart__fill').map((item) => item.attributes('style'))).toEqual(
      ['--bar-size: 100%;', '--bar-size: 33.33333333333333%;', '--bar-size: 0%;'],
    );
    await wrapper.setProps({ layout: 'stacked', basis: 60, showShare: true });
    expect(wrapper.get('.app-bar-chart__segment[data-key="a"]').attributes('style')).toContain(
      '50%',
    );
    expect(wrapper.get('.app-bar-chart__legend-entry[data-key="a"]').text()).toContain('50%');
    await wrapper.setProps({ rows: [{ key: 'zero', label: 'Zero', value: 0 }], basis: 'total' });
    expect(wrapper.get('.app-bar-chart__segment').attributes('style')).toContain('0%');
    expect(wrapper.text()).not.toContain('NaN');
  });

  it('shows data for a 90-day chart in a keyboard-reachable disclosure', async () => {
    const rows = Array.from({ length: 90 }, (_, i) => ({
      key: String(i),
      label: `Day ${i + 1}`,
      value: i,
    }));
    const wrapper = mount(AppBarChart, {
      props: { label: 'Events', rows, layout: 'vertical', detailsLabel: 'Chart data' },
      global,
    });
    expect(wrapper.findAll('.app-bar-chart__column')).toHaveLength(90);
    const button = wrapper.get('button[aria-expanded]');
    expect(button.text()).toBe('Chart data');
    expect(button.attributes('aria-expanded')).toBe('false');
    await button.trigger('click');
    expect(button.attributes('aria-expanded')).toBe('true');
    expect(wrapper.findAll('[role="region"] li')).toHaveLength(90);
    expect(wrapper.findAll('[role="region"] li').at(-1)?.text()).toContain('89');
  });

  it('renders actual quota readings even when over the limit or the limit is zero', async () => {
    const wrapper = mount(AppCapacityMeter, {
      props: { label: 'Members', value: 12, max: 10, valueText: '12 / 10', warning: true },
      global,
    });
    expect(wrapper.get('[role="meter"]').attributes('aria-valuenow')).toBe('100');
    expect(wrapper.get('[role="meter"]').attributes('aria-valuetext')).toBe('12 / 10');
    await wrapper.setProps({ value: 0, max: 0, valueText: '0 / 0' });
    expect(wrapper.get('[role="meter"]').attributes('aria-valuenow')).toBe('0');
    expect(wrapper.get('[role="meter"]').attributes('aria-valuetext')).toBe('0 / 0');
    await wrapper.setProps({ layout: 'ring', value: 40, max: 100, valueText: '40%' });
    expect(wrapper.get('[role="meter"]').attributes('aria-valuenow')).toBe('40');
    expect(wrapper.get('.app-capacity-meter__ring').attributes('style')).toContain('144deg');
  });

  it('uses actual elapsed time and both series on a single scale, preserving annotations', () => {
    const entries = [
      { id: 'later', at: 10, value: 40, secondary: 44, marked: true, annotation: 'Errors: 1' },
      { id: 'first', at: 1, value: 20, secondary: 24 },
      { id: 'invalid', at: NaN, value: 999 },
    ];
    const wrapper = mount(AppTimeSeries, {
      props: {
        label: 'Speed',
        entries,
        secondaryLabel: 'Raw',
        unit: 'WPM',
        detailsLabel: 'Data',
        formatAt: (value) => `${value} s`,
        ceiling: 20,
      },
      global,
    });
    expect(wrapper.findAll('polyline')).toHaveLength(2);
    expect(wrapper.findAll('circle')).toHaveLength(2);
    expect(wrapper.get('.app-time-series__scale').text()).toContain('44');
    expect(wrapper.findAll('circle').at(-1)?.attributes('fill')).toBe('var(--danger)');
    expect(wrapper.findAll('[role="region"] li').at(-1)?.text()).toContain('Errors: 1');
    expect(entries[0]?.id).toBe('later');
  });
});
