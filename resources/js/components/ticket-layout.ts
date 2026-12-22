type Sheet = { start: number; split: number; end: number; scrollable: boolean };

export type Stack = {
    wide: boolean;
    height: number;
    sheets: Sheet[];
};

// A wide ticket has two reading columns of the same width as a single ticket.
function stack(lines: number[], limit: number, wide: boolean): Stack {
    const sheets: Sheet[] = [];
    const maxHeight = Math.max(limit, 64);
    let height = 0;
    let end = 0;
    function column() {
        const start = end;
        let used = 0;
        while (
            end < lines.length &&
            (end === start || used + lines[end] <= limit)
        ) {
            used += lines[end++];
        }
        height = Math.max(height, used);
    }
    while (end < lines.length) {
        const start = end;
        column();
        const split = end;
        if (wide) column();
        const scrollable =
            lines[start] > maxHeight ||
            (split < end && lines[split] > maxHeight);
        sheets.push({ start, split, end, scrollable });
    }
    // A single oversized dish scrolls inside the sheet. Leave at least one readable row.
    return { wide, height: Math.min(height, maxHeight), sheets };
}

export function layoutTickets(
    cards: HTMLElement[],
    columns: number,
    available: number,
    previous: Record<string, Stack>,
) {
    const options = cards.map((card) => {
        const id = card.dataset.ticket!;
        const lines = Array.from(
            card.querySelectorAll('li'),
            (line) => line.getBoundingClientRect().height,
        );
        const header = card.querySelector('header')!.offsetHeight;
        const room =
            Math.min(available, columns === 1 ? 620 : 455) - header - 4;
        function measure(wide: boolean) {
            let plan = stack(lines, room, wide);
            // Each additional sheet repeats the header, range strip and tabs.
            const controls = plan.sheets.length > 1 ? 100 : 0;
            if (controls) plan = stack(lines, room - controls, wide);
            const height = header + plan.height + controls;
            const hidden = lines
                .slice(plan.sheets[0].end)
                .reduce(
                    (sum, line) => sum + line,
                    (plan.sheets.length - 1) * (header + controls),
                );
            return { id, plan, height, hidden };
        }
        const single = measure(false);
        if (
            columns < 3 ||
            (single.plan.sheets.length === 1 && !previous[id]?.wide)
        )
            return [single];
        return [single, measure(true)];
    });

    type Row = (typeof options)[number][number][];
    // Work backwards so each possible row can reuse the best layout after it.
    // The four-slot limit bounds the number of alternatives per ticket.
    const rows: Row[] = [];
    const costs: number[] = [];
    costs[cards.length] = 0;
    for (let i = cards.length - 1; i >= 0; i--) {
        costs[i] = Infinity;
        function visit(row: Row, free: number) {
            const choices = options[i + row.length];
            if (!free || !choices) {
                const tallest = Math.max(...row.map((item) => item.height));
                const gaps = row.reduce(
                    (sum, item) =>
                        sum +
                        (tallest - item.height) * (item.plan.wide ? 2 : 1),
                    0,
                );
                // Compare actual board height and wasted or hidden space in column pixels.
                const hidden = row.reduce((sum, item) => sum + item.hidden, 0);
                const score =
                    tallest * columns + gaps + hidden + costs[i + row.length];
                if (score < costs[i]) {
                    rows[i] = row;
                    costs[i] = score;
                }
                return;
            }
            // An arrival must not resize a ticket already being read.
            const prior = previous[choices[0].id];
            for (const option of choices) {
                if (option.plan.wide && free < 2) continue;
                if (
                    prior &&
                    prior.sheets.at(-1)?.end ===
                        option.plan.sheets.at(-1)?.end &&
                    choices.length > 1 &&
                    free >= 2 &&
                    prior.wide !== option.plan.wide
                )
                    continue;
                visit([...row, option], free - (option.plan.wide ? 2 : 1));
            }
        }
        visit([], columns);
    }
    const result: Record<string, Stack> = {};
    for (let i = 0; i < cards.length; i += rows[i].length) {
        for (const item of rows[i]) result[item.id] = item.plan;
    }
    return result;
}
