// The Recall tools against its pages. Started by mcp.sh.
import assert from 'node:assert/strict';
import {call, checkTools, denied, seed, web} from './mcp-client.mjs';

const read = (as, action, args) => call(as, 'recall_read', action, args);
const write = (as, action, args) => call(as, 'recall_write', action, args);
const lock = {front: 'Why did the deploy hang & wait?', back: 'The migration held a lock.', deck: 'Ops'};
await checkTools('recall', 'add', lock);

const task_id = await call('member', 'create_task', undefined, {project_name: 'Home', title: 'Fix deploy hang'});
const added = await write('member', 'add', {...lock, task_id, request_key: 'lock'});
const {id: card_id, revision} = added.item;
assert.deepEqual(added.item.task, {id: task_id, title: 'Fix deploy hang'});
assert.deepEqual(await write('member', 'add', {...lock, task_id, request_key: 'lock'}), added);
const due = await read('reader', 'due');
assert.deepEqual([due.account, due.counts.due, due.items.map(({id}) => id)], ['member', 1, [card_id]]);
assert.equal(due.today, new Intl.DateTimeFormat('en-CA', {timeZone: 'America/New_York'}).format());

const open = await web('member');
const page = query => open({controller: 'RecallController', action: 'index', plugin: 'Recall', ...query});
assert.ok((await page({})).includes(lock.front));
const graded = await write('member', 'grade', {card_id, revision, grade: 'good'});
assert.deepEqual([graded.item.interval_days, graded.item.revision], [3, revision + 1]);
assert.deepEqual(await write('member', 'grade', {card_id, revision, grade: 'good'}), graded);
assert.deepEqual((await read('member', 'due')).items, []);
assert.ok(!(await page({})).includes(lock.front), 'a graded card has left the review page');
const undone = await write('member', 'undo_grade', {card_id, revision: graded.item.revision});
assert.equal(undone.item.due_day, due.today);
assert.ok((await page({})).includes(lock.front));
assert.match((await write('member', 'update', {card_id, revision, back: 'x'})).error, /changed since that revision/);
const updated = await write('member', 'update', {card_id, revision: undone.item.revision, back: 'Run the migration first.'});
assert.equal(updated.item.front, lock.front);
assert.ok((await page({card: card_id})).includes('Run the migration first.'));
assert.deepEqual((await read('reader', 'list', {task_id})).items.map(({id}) => id), [card_id]);
assert.ok((await page({view: 'cards', task: task_id})).includes(lock.front));
console.log('PASS add from a task once, grade once, undo, update; the Recall pages show the same');

for (const as of ['manager', 'stranger', 'boss']) {
    assert.deepEqual((await read(as, 'list')).items, []);
    assert.deepEqual(await read(as, 'get', {card_id}), denied);
    for (const [action, args] of Object.entries({update: {front: 'x'}, grade: {grade: 'good'}, undo_grade: {}})) {
        assert.deepEqual(await write(as, action, {card_id, revision: updated.item.revision, ...args}), denied, as + ' ' + action);
    }
}
assert.deepEqual(await write('stranger', 'add', {...lock, task_id}), denied);
assert.deepEqual(await read('stranger', 'list', {task_id}), denied);
assert.deepEqual(await read('member', 'get', {card_id: 99999}), denied);
assert.match((await write('member', 'add', {front: ' ', back: 'A'})).error, /^front: /);
assert.ok((await write('member', 'grade', {card_id, revision: updated.item.revision, grade: 'perfect'})).error);
assert.deepEqual((await read('member', 'get', {card_id})).item, updated.item);
console.log('PASS another member, a stranger and an app admin reach nothing, bad values change nothing');
