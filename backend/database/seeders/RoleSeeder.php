<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * 4 system roles (tenant_id = NULL) और उनकी permissions।
 * PermissionSeeder पहले चलना चाहिए।
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $all = PermissionSeeder::all();

        $roles = [
            Role::OWNER => [
                'name' => 'Owner',
                'description' => 'Full access including billing and deleting the workspace',
                'permissions' => $all,
            ],
            Role::ADMIN => [
                'name' => 'Admin',
                'description' => 'Full access except billing changes and deleting the workspace',
                'permissions' => array_values(array_diff($all, ['billing.manage', 'workspace.delete'])),
            ],
            Role::MANAGER => [
                'name' => 'Manager',
                'description' => 'Runs contacts, leads, campaigns and the team inbox',
                'permissions' => [
                    'workspace.view', 'members.view', 'whatsapp.view',
                    'inbox.view_all', 'inbox.view_assigned', 'inbox.reply', 'inbox.assign',
                    'contacts.view', 'contacts.create', 'contacts.update', 'contacts.delete',
                    'contacts.import', 'contacts.export', 'contacts.view_all', 'contacts.assign',
                    'leads.view_all', 'leads.view', 'leads.create', 'leads.update', 'leads.delete', 'leads.assign', 'leads.export',
                    'tasks.view', 'tasks.create', 'tasks.update', 'tasks.delete', 'tasks.assign',
                    'campaigns.view', 'campaigns.create', 'campaigns.send',
                    'templates.view', 'templates.manage',
                    'automations.view', 'automations.manage',
                    'teams.view', 'teams.manage', 'reports.view',
                    'assets.view', 'assets.upload', 'assets.manage',
                ],
            ],
            Role::AGENT => [
                'name' => 'Agent',
                'description' => 'Handles assigned chats in the team inbox',
                'permissions' => [
                    'inbox.view_assigned', 'inbox.reply',
                    'contacts.view', 'contacts.create', 'contacts.update',
                    'leads.view', 'leads.create', 'leads.update',
                    'tasks.view', 'tasks.create', 'tasks.update',
                    'assets.view',
                ],
            ],
        ];

        foreach ($roles as $slug => $data) {
            $role = Role::updateOrCreate(
                ['tenant_id' => null, 'slug' => $slug],
                ['name' => $data['name'], 'description' => $data['description'], 'is_system' => true],
            );

            $role->permissions()->sync(
                Permission::whereIn('name', $data['permissions'])->pluck('id')
            );
        }
    }
}
