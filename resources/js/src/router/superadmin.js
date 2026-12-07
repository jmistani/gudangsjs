export default [{
        path: '/inventory/duplicates',
        name: 'inventory-duplicates',
        component: () => import('@/views/gudang/barang/ManageDuplicates.vue'),
        meta: { requiresAuth: true, pageTitle: 'Kelola Barang Duplikat', resource: 'user', action: 'manage' },
    }, {
        path: '/admin/users',
        name: 'admin-users',
        component: () =>
            import ('@/views/admin/auth/User.vue'),
        meta: {
            requiresAuth: true,
            pageTitle: 'User List',
            breadcrumb: [{
                    text: 'Home',
                    to: { name: 'home' }
                },
                {
                    text: 'Users',
                    active: true,

                },
            ],
            resource: 'user',
            action: 'manage',
        },
    },

]