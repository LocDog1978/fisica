/* Real browser DOM regression tests; the upstream response is simulated. */
window.setTimeout(async () => {
    const checks = [];
    const check = (condition, name) => { if (!condition) throw new Error(name); checks.push(name); };
    const root = document.querySelector('[data-fisica-horarios]');
    const control = name => root.querySelector(`[data-horarios-control="${name}"]`);
    const set = (name, value) => { control(name).value = value; control(name).dispatchEvent(new Event('input')); };
    const cards = () => [...root.querySelectorAll('.lesson')];
    const change = async lessons => {
        testSnapshot = {...testSnapshot, lessons, version: testSnapshot.version + 'x'};
        await poll();
    };
    try {
        check(pollInterval === 30000, 'poll every 30 seconds');
        check(cards().length === 3 && new Set(cards().map(c => c.dataset.lessonId)).size === 3, 'multiple and simultaneous occurrences render individually');
        check(root.querySelectorAll('.day').length === 5, 'original five weekday columns');
        check(cards()[0].textContent.includes('Sala A') && cards()[1].textContent.includes('Sala B'), 'each simultaneous class keeps its room');
        set('turno', 'T'); check(cards().length === 1, 'shift filter');
        set('turno', ''); set('dia', '1'); check(cards().length === 0, 'weekday filter');
        set('dia', ''); set('q', 'Professor B'); check(cards().length === 1, 'teacher search');
        set('q', 'Sala A'); check(cards().length === 1, 'room search');
        root.querySelector('[data-horarios-clear]').click();
        check(cards().length === 3 && Object.values(Object.fromEntries(['q','periodo','dia','turno'].map(k=>[k,control(k).value]))).every(v=>v===''), 'clear filters');
        set('periodo', 'Grupo A'); set('q', 'Física'); control('q').focus();
        const changed = structuredClone(testLessons);
        Object.assign(changed[0], {professor:'Novo professor', sala:'Nova sala', turma:'9', inicio:'07:10', fim:'08:00', codigo:'FIS 01-12345', data:'10/12/2026', observacoes:'Observação de teste'});
        await change(changed);
        check(control('periodo').value === 'Grupo A' && control('q').value === 'Física' && document.activeElement === control('q'), 'automatic refresh preserves filters and focus');
        const updated = cards().find(c=>c.dataset.lessonId==='a').textContent;
        check(['Novo professor','Nova sala','Turma 9','07:10–08:00','FIS 01-12345','10/12/2026','Observação de teste'].every(t=>updated.includes(t)), 'time, teacher, room, group, code, date and notes update without reload');
        set('q','');
        await change([...changed, {...changed[0], id:'d', disciplina:'Outra disciplina', dia:2, sala:'Outra sala'}]);
        check(cards().length === 4 && root.querySelectorAll('.day')[2].textContent.includes('Outra disciplina'), 'inclusion and changed weekday');
        await change(changed.filter(l=>l.id!=='b'));
        check(cards().length === 2 && !cards().some(c=>c.dataset.lessonId==='b'), 'deletion preserves other occurrences');
        const html = root.querySelector('[data-horarios-results]').innerHTML;
        for (const failure of ['network','http']) {
            testMode = failure; await poll();
            check(root.querySelector('[data-horarios-results]').innerHTML === html, failure+' keeps rendered classes');
        }
        testMode = 'valid'; testSnapshot.lessons = [{id:'bad'}]; testSnapshot.version += 'bad'; await poll();
        check(root.querySelector('[data-horarios-results]').innerHTML === html, 'malformed response keeps rendered classes');
        testSnapshot = {lessons: changed, version:'restored', semestre:'2026/2', stale:true}; await poll();
        check(cards().length === 3 && root.querySelector('[data-horarios-status]').textContent.includes('última versão válida'), 'server stale cache renders and reports outage');
        testSnapshot.stale = false; await poll();
        check(!root.querySelector('[data-horarios-status]').textContent.includes('indisponível'), 'automatic recovery');
        testMode = 'pending'; const pending = poll(); const before = testRequests; await poll();
        check(testRequests === before, 'overlapping browser requests suppressed');
        resolvePending({ok:true,json:async()=>testSnapshot}); await pending; testMode='valid';
        set('q','<img');
        await change([{...changed[0],disciplina:'<img src=x onerror=alert(1)>',observacoes:'<script>alert(1)</script>'}]);
        check(cards().length===1 && !root.querySelector('.lesson img') && !root.querySelector('.lesson script'), 'sheet content escaped as text');
        set('q','');
        await change([]);
        check(cards().length===0 && root.querySelector('.empty'), 'valid empty snapshot clears classes');
        check(control('periodo').value==='Grupo A', 'active group filter survives removal of last class');
        await change(changed);
        const columns = getComputedStyle(root.querySelector('.filters')).gridTemplateColumns.split(' ').length;
        check(columns === (innerWidth <= 480 ? 1 : innerWidth <= 800 ? 2 : 4), 'responsive filter columns');
        const grid = root.querySelector('.days');
        check(getComputedStyle(grid).display === (innerWidth <= 800 ? 'flex' : 'grid'), 'original responsive weekly grid');
        check(document.documentElement.scrollWidth <= innerWidth, 'no page overflow');
        check(getComputedStyle(root).fontFamily.includes('Inter') && getComputedStyle(root).backgroundColor==='rgb(244, 247, 251)', 'original typography and background');
        parent.postMessage({suite:'horarios',result:'PASS',width:innerWidth,checks}, '*');
    } catch (error) {
        parent.postMessage({suite:'horarios',result:'FAIL',width:innerWidth,error:error.message,checks}, '*');
    }
}, 50);
