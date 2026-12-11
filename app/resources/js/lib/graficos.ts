import {
    BarElement,
    CategoryScale,
    Chart,
    Legend,
    LineElement,
    LinearScale,
    PointElement,
    Tooltip,
} from 'chart.js';

Chart.register(
    BarElement,
    CategoryScale,
    LinearScale,
    LineElement,
    PointElement,
    Tooltip,
    Legend,
);

/**
 * Paleta categórica validada (ordem fixa, segura para daltonismo) e cores de
 * texto/grade para os temas claro e escuro. As cores seguem a série, nunca a posição.
 */
export const temas = {
    light: {
        series: ['#257de0', '#f47230', '#00b894', '#f2a600'],
        texto: '#666666',
        grade: '#e7e7e7',
        eixo: '#c2c2c2',
        superficie: '#ffffff',
    },
    dark: {
        series: ['#338ced', '#e76624', '#00a888', '#d28e05'],
        texto: '#9c9c9c',
        grade: '#303030',
        eixo: '#474747',
        superficie: '#191919',
    },
} as const;

export type Tema = (typeof temas)['light' | 'dark'];
