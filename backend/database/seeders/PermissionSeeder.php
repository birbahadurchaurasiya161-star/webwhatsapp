<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

/**
 * सारी permissions (code में तय)। दोबारा चलाने पर duplicate नहीं बनतीं (updateOrCreate)।
 */
class PermissionSeeder extends Seeder
{
    /** group => [permission => description] */
    public const PERMISSIONS = [
        'workspace' => [
            'workspace.view' => 'View workspace settings',
            'workspace.update' => 'Update workspace settings',
            'workspace.delete' => 'Delete the workspace',
        ],
        'members' => [
            'members.view' => 'View team members',
            'members.invite' => 'Invite team members',
            'members.update' => 'Change member roles',
            'members.remove' => 'Remove team members',
        ],
        'roles' => [
            'roles.manage' => 'Create and edit custom roles',
        ],
        'billing' => [
            'billing.view' => 'View plan and invoices',
            'billing.manage' => 'Change plan and payment method',
        ],
        'whatsapp' => [
            'whatsapp.view' => 'View connected WhatsApp numbers',
            'whatsapp.manage' => 'Connect or disconnect WhatsApp numbers',
        ],
        'inbox' => [
            'inbox.view_all' => 'View all conversations',
            'inbox.view_assigned' => 'View conversations assigned to me',
            'inbox.reply' => 'Reply to conversations',
            'inbox.assign' => 'Assign conversations to agents',
        ],
        'contacts' => [
            'contacts.view' => 'View contacts (own only, unless View all)',
            'contacts.view_all' => 'View all contacts of the workspace',
            'contacts.create' => 'Create contacts',
            'contacts.update' => 'Edit contacts',
            'contacts.delete' => 'Delete contacts',
            'contacts.import' => 'Import contacts',
            'contacts.export' => 'Export contacts',
            'contacts.assign' => 'Assign contacts to team members',
        ],
        'leads' => [
            'leads.view' => 'View leads (own only, unless View all)',
            'leads.view_all' => 'View all leads of the workspace',
            'leads.create' => 'Create leads',
            'leads.update' => 'Edit leads',
            'leads.delete' => 'Delete leads',
            'leads.assign' => 'Assign leads to team members',
            'leads.export' => 'Export leads',
        ],
        'lead_sources' => [
            'lead_sources.manage' => 'Create and edit custom lead sources',
        ],
        'tasks' => [
            'tasks.view' => 'View tasks',
            'tasks.create' => 'Create tasks',
            'tasks.update' => 'Edit and complete tasks',
            'tasks.delete' => 'Delete any task',
            'tasks.assign' => 'Assign tasks to team members',
        ],
        'templates' => [
            'templates.view' => 'View WhatsApp message templates',
            'templates.manage' => 'Create, delete and sync WhatsApp message templates',
        ],
        'automations' => [
            'automations.view' => 'View WhatsApp automations and their logs',
            'automations.manage' => 'Create, edit, enable and disable automations',
        ],
        'assets' => [
            'assets.view' => 'Browse the asset and template library',
            'assets.upload' => 'Upload images and save stock photos or designs',
            'assets.manage' => 'Approve, disable and delete workspace assets',
        ],
        'campaigns' => [
            'campaigns.view' => 'View campaigns',
            'campaigns.create' => 'Create and edit campaigns',
            'campaigns.send' => 'Send or schedule campaigns',
        ],
        'teams' => [
            'teams.view' => 'View teams',
            'teams.manage' => 'Create and edit teams',
        ],
        'integrations' => [
            'integrations.manage' => 'Connect integrations',
        ],
        'reports' => [
            'reports.view' => 'View analytics and reports',
        ],
        'audit' => [
            'audit_logs.view' => 'View audit logs',
        ],
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $group => $permissions) {
            foreach ($permissions as $name => $description) {
                Permission::updateOrCreate(
                    ['name' => $name],
                    ['group' => $group, 'description' => $description],
                );
            }
        }
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::PERMISSIONS)));
    }
}
