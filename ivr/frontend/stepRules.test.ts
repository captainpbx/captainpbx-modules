import { describe, expect, it } from 'vitest';
import { formToGraph, graphToForm } from './ivrFormModel';
import type { IvrGraph } from './IvrBuilder';
import { findCircle, isUnlisted, makeRule, readRule, ruleShort, rulesOf, type CallStep } from './stepRules';

const step: CallStep = { kind: 'agi', id: 'S', name: 'Check', results: ['vip', 'new'], asks: false };
const node = (id: string, kind = 'agi') => ({ id, kind, label: id });
const edge = (from: string, to: string) => ({ from_node_id: from, to_node_id: to });

describe('rules of a script step', () => {
  it('makes only keys the server accepts', () => {
    expect(makeRule('is', ' vip ', '')).toBe('is:vip');
    expect(makeRule('is', 'past due', '')).toBeNull();
    expect(makeRule('sw', '', '')).toBeNull();
    expect(makeRule('bt', '99', '1')).toBe('bt:1:99');
    expect(makeRule('bt', '1', '')).toBeNull();
    expect(readRule('else')).toBeNull();
    expect([ruleShort('is:vip'), ruleShort('sw:90'), ruleShort('bt:1:99'), ruleShort('else')]).toEqual(['vip', '90…', '1–99', 'else']);
  });

  it('shows new answers of the script, keeps old lines, and puts the closest match first', () => {
    const rules = rulesOf({ rules: ['bt:1:999', 'bt:10:20', 'sw:9', 'sw:90', 'is:VIP'] }, ['is:gone', 'else', 'failed'], step);
    expect(rules).toEqual(['is:gone', 'is:VIP', 'is:new', 'sw:90', 'sw:9', 'bt:10:20', 'bt:1:999']);
    expect(isUnlisted('is:gone', step)).toBe(true);
    expect(isUnlisted('is:VIP', step)).toBe(false);
    expect(isUnlisted('is:gone', { ...step, results: [] })).toBe(false);
  });

  it('finds a circle of scripts, but not one with a menu', () => {
    expect(findCircle({ nodes: [node('a'), node('b', 'play'), node('c')], edges: [edge('c', 'a'), edge('a', 'b'), edge('b', 'a')] })).toEqual(['a', 'b']);
    expect(findCircle({ nodes: [node('a'), node('m', 'menu')], edges: [edge('a', 'm'), edge('m', 'a')] })).toEqual([]);
    expect(findCircle({ nodes: [node('a'), node('b'), node('c')], edges: [edge('a', 'b'), edge('a', 'c'), edge('b', 'c')] })).toEqual([]);
  });
});

it('keeps a script and its lines when the form is used', () => {
  const at = { canvas_x: 0, canvas_y: 0 };
  const graph: IvrGraph = {
    entry_node_id: 'M',
    nodes: [
      { id: 'M', kind: 'menu', label: 'Menu', config: { digits: ['1'] }, ...at },
      { id: 'S', kind: 'agi', label: 'Check', config: { step_id: 'X', rules: ['sw:9'] }, ...at },
      { id: 'E', kind: 'hangup', label: 'End', config: {}, ...at },
    ],
    edges: [
      { from_node_id: 'M', to_node_id: 'S', match_key: '1' },
      { from_node_id: 'S', to_node_id: 'E', match_key: 'is:vip' },
      { from_node_id: 'S', to_node_id: 'E', match_key: 'else' },
    ],
  };
  const form = graphToForm(graph);
  expect(form.digits[0]?.ai).toBe(true);
  const next = formToGraph(form, graph);
  expect(next.nodes.find((n) => n.id === 'S')).toMatchObject({ kind: 'agi', config: { step_id: 'X', rules: ['sw:9'] } });
  expect(next.edges.filter((e) => e.from_node_id === 'S').map((e) => e.match_key)).toEqual(['is:vip', 'else']);
});
