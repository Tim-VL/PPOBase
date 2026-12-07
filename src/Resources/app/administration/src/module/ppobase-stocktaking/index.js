/** Stocktaking lives under the native Catalogue menu. */
import './page/ppobase-stocktaking-index';
import './page/ppobase-stocktaking-detail';

Shopware.Module.register('ppobase-stocktaking', {
    type: 'plugin',
    name: 'ppobase-stocktaking',
    title: 'Stocktaking',
    description: 'Physical warehouse stocktaking',
    icon: 'regular-boxes',
    color: '#526F86',
    routes: {
        index: { component: 'ppobase-stocktaking-index', path: 'index' },
        detail: { component: 'ppobase-stocktaking-detail', path: 'detail/:id',
            props: { default: route => ({ countId: route.params.id }) },
            meta: { parentPath: 'ppobase.stocktaking.index' } },
    },
    navigation: [{
        id: 'ppobase-stocktaking-catalogue',
        label: 'Stocktaking',
        path: 'ppobase.stocktaking.index',
        parent: 'sw-catalogue',
        icon: 'regular-boxes',
        position: 60,
        privilege: 'product.editor',
    }],
});
