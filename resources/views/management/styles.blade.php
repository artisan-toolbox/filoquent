<style>
    :root {
        color-scheme: light dark;
        --page: #f5f5f2; --panel: #fff; --soft: #f6f6f3; --text: #242522; --muted: #5f655e;
        --line: #dedfd9; --control: #aaafa5; --ink: #282a27; --on-ink: #fff; --focus: #a63723;
        --disk-bg: #edf1f4; --disk: #35546a; --variant-bg: #f2eef7; --variant: #674d7e;
        --open-bg: #ffede6; --open: #913a23; --waiting-bg: #fcf1d9; --waiting: #785116;
        --done-bg: #e8f3eb; --done: #356247; --brand: #ff7964;
    }
    @media (prefers-color-scheme: dark) {
        :root {
            --page: #171917; --panel: #222522; --soft: #2a2d29; --text: #f1f1e9; --muted: #b7bbaf;
            --line: #41453e; --control: #73796c; --ink: #eceee6; --on-ink: #1c201a; --focus: #ffab92;
            --disk-bg: #2c3b45; --disk: #b5d4ea; --variant-bg: #3a3242; --variant: #dec5ed;
            --open-bg: #462f27; --open: #ffb199; --waiting-bg: #403724; --waiting: #f1d597;
            --done-bg: #2c3c30; --done: #b7e4c2;
        }
    }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--page); color: var(--text); font: 1rem/1.45 system-ui, sans-serif; }
    .shell { width: min(100% - 2rem, 76rem); margin-inline: auto; }
    .brand-bar { background: #242725; color: #fafaf5; }
    .brand-line, .brand, .connection, .jump, .badges, .action, .report-footer, .report-footer nav { display: flex; align-items: center; }
    .brand-line { min-height: 3.75rem; gap: .9rem; }
    .brand { gap: .52rem; font-weight: 720; font-size: 1.1rem; letter-spacing: -.04em; }
    .workspace { font-size: .82rem; color: #c8ccc3; border-left: 1px solid #62655c; padding-left: .9rem; }
    .connection { margin-left: auto; flex-wrap: wrap; justify-content: flex-end; gap: .35rem; min-width: 0; font-size: .77rem; color: #c8ccc3; }
    .connection code { color: #fafaf5; overflow-wrap: anywhere; }
    code, time { font-family: ui-monospace, 'SFMono-Regular', Consolas, monospace; }
    main { padding-block: clamp(1.8rem, 5vw, 3.75rem) 4rem; }
    h1, h2, p { margin: 0; }
    h1 { font-size: clamp(2rem, 4.2vw, 3.4rem); font-weight: 650; letter-spacing: -.065em; line-height: 1.04; }
    .intro p, .report-heading p, .empty, .report-footer { color: var(--muted); }
    .intro p { margin-top: .65rem; font-size: 1rem; }
    a { color: inherit; text-underline-offset: .18em; }
    :focus-visible { outline: 3px solid var(--focus); outline-offset: 3px; }
    .skip, .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    .skip:focus-visible { z-index: 1; width: auto; height: auto; padding: .6rem; clip-path: none; background: var(--panel); }
    .filters { display: flex; flex-wrap: wrap; align-items: end; gap: .8rem; margin-top: 1.5rem; }
    .filters label { flex: 1 1 8rem; min-width: 0; font-size: .79rem; font-weight: 650; }
    .filters .search-field { flex: 3 1 100%; }
    input, select, button { font: inherit; }
    input, select { display: block; width: 100%; min-width: 0; min-height: 2.8rem; margin-top: .27rem; padding: .55rem .75rem; border: 1px solid var(--control); border-radius: .57rem; background: var(--panel); color: var(--text); font-size: 1rem; font-weight: 400; }
    input::placeholder { color: var(--muted); opacity: 1; }
    .button, .acknowledge { display: inline-flex; align-items: center; justify-content: center; min-height: 2.75rem; border-radius: .5rem; font: 600 .83rem/1.2 system-ui, sans-serif; text-decoration: none; cursor: pointer; }
    .button { padding: .6rem 1rem; border: 1px solid var(--control); color: var(--text); background: var(--panel); }
    .button.primary { min-width: 5.8rem; min-height: 2.8rem; background: var(--ink); color: var(--on-ink); border-color: var(--ink); }
    .button:hover, .acknowledge:hover { filter: brightness(.92); }
    .clear { display: inline-flex; align-items: center; min-height: 2.75rem; font-size: .87rem; }
    .notice { margin-top: 1.25rem; padding: .65rem 1rem; border-radius: .5rem; color: var(--done); background: var(--done-bg); }
    .jump { flex-wrap: wrap; column-gap: 1.4rem; margin: 1.1rem 0 .55rem; }
    .jump a { display: inline-flex; gap: .3rem; align-items: center; min-height: 2.75rem; font-weight: 600; font-size: .86rem; text-decoration: none; }
    .jump a:hover, .clear:hover { text-decoration: underline; }
    .jump span { color: var(--muted); }
    .report { scroll-margin-top: 1rem; margin-bottom: 1.5rem; background: var(--panel); border: 1px solid var(--line); border-radius: .9rem; overflow: clip; }
    .report-heading { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .7rem 1rem; padding: 1.15rem; border-bottom: 1px solid var(--line); }
    h2 { font-size: 1.45rem; font-weight: 680; line-height: 1.2; letter-spacing: -.045em; }
    .total { display: inline-block; margin-left: .45rem; font-size: .8rem; font-weight: 550; color: var(--muted); letter-spacing: normal; }
    .report-heading p { margin-top: .25rem; font-size: .86rem; }
    .switch { display: inline-flex; padding: .18rem; border: 1px solid var(--line); border-radius: .65rem; background: var(--soft); }
    .switch a { display: inline-flex; align-items: center; min-height: 2.5rem; border-radius: .45rem; padding: .3rem .75rem; color: var(--muted); font-size: .83rem; text-decoration: none; }
    .switch [aria-current] { background: var(--panel); color: var(--text); box-shadow: 0 1px 3px #0002; font-weight: 650; }
    .findings { padding: 0; margin: 0; list-style: none; }
    .finding { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: start; gap: .8rem; padding: 1rem 1.15rem; }
    .finding + .finding { border-top: 1px solid var(--line); }
    .file, .action { grid-column: 1 / -1; min-width: 0; }
    .file summary { display: flex; align-items: center; gap: .42rem; width: fit-content; max-width: 100%; min-height: 2.75rem; cursor: pointer; list-style: none; }
    .file summary::-webkit-details-marker { display: none; }
    .chevron { flex: none; color: var(--muted); font-size: 1.35rem; line-height: 1; }
    details[open] .chevron { transform: rotate(90deg); }
    .filename { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 640; font-size: .96rem; }
    .full-path { display: block; padding: .5rem .65rem; margin: .15rem 0 .6rem; border-radius: .4rem; background: var(--soft); font-size: .78rem; overflow-wrap: anywhere; }
    .badges { flex-wrap: wrap; gap: .35rem; }
    .badge, .status { max-width: 100%; padding: .18rem .5rem; border-radius: .35rem; font-size: .73rem; line-height: 1.5; overflow-wrap: anywhere; }
    .badge { font-weight: 600; } .badge span { font-weight: 400; }
    .disk { background: var(--disk-bg); color: var(--disk); } .variant { background: var(--variant-bg); color: var(--variant); }
    .status { display: inline-block; border-radius: 2rem; font-weight: 600; }
    .status::before { content: ''; display: inline-block; width: .41rem; height: .41rem; margin: 0 .35rem .07rem 0; border-radius: 50%; background: currentColor; }
    .open { color: var(--open); background: var(--open-bg); } .waiting { color: var(--waiting); background: var(--waiting-bg); } .resolved { color: var(--done); background: var(--done-bg); }
    .detail { display: grid; min-width: 0; gap: .16rem; overflow-wrap: anywhere; font-size: .84rem; }
    .label { font-size: .75rem; color: var(--muted); }
    time { font-size: .78rem; font-variant-numeric: tabular-nums; }
    .action { justify-content: space-between; gap: .2rem .65rem; flex-wrap: wrap; }
    .acknowledge { background: transparent; border: 0; padding: .25rem 0; color: var(--text); text-decoration: underline; text-underline-offset: .18em; }
    .report-footer { flex-wrap: wrap; justify-content: space-between; gap: .5rem 1rem; padding: .7rem 1.15rem; background: var(--soft); border-top: 1px solid var(--line); font-size: .78rem; }
    .report-footer nav { gap: .4rem; flex-wrap: wrap; }
    .empty { display: grid; gap: .25rem; justify-items: start; padding: 1.75rem 1.15rem; font-size: .9rem; }
    .empty strong { font-weight: 600; color: var(--text); }
    @media (max-width: 29rem) {
        .workspace { display: none; }
        .detail { grid-column: 1 / -1; }
    }
    @media (min-width: 46rem) {
        .shell { width: min(100% - 4rem, 76rem); }
        .filters .search-field { flex-basis: 16rem; }
        .report-heading { padding: 1.4rem 1.55rem; }
        .finding { padding: .85rem 1.55rem; grid-template-columns: minmax(0, 2.4fr) minmax(0, 1.4fr) minmax(0, 1fr) minmax(0, 1fr); align-items: center; gap: 1rem; }
        .file, .action { grid-column: auto; }
        .action { flex-direction: column; align-items: flex-end; text-align: right; }
        .file summary { min-height: 2rem; }
        .report-footer { padding-inline: 1.55rem; }
    }
</style>
