<?php
defined('MOODLE_INTERNAL') || die();
$string['pluginname']                       = 'AI Roleplay - Notifications';
$string['notification_assigned_subject']    = 'New roleplay assigned: {$a->scenario}';
$string['notification_assigned_body']       = 'Hi {$a->firstname}, you have been assigned "{$a->scenario}". Due: {$a->due_date}. Start here: {$a->url}';
$string['notification_reminder_subject']    = 'Reminder: {$a->scenario} due in {$a->days} day(s)';
$string['notification_reminder_body']       = 'Hi {$a->firstname}, your roleplay "{$a->scenario}" is due in {$a->days} day(s) on {$a->due_date}. Start: {$a->url}';
$string['notification_evaluated_subject']   = 'Your roleplay results: {$a->scenario}';
$string['notification_evaluated_body']      = 'Your roleplay "{$a->scenario}" has been evaluated. Score: {$a->score}/100 - {$a->result}. View feedback: {$a->url}';
$string['notification_remediation_subject'] = 'Additional practice recommended: {$a->scenario}';
$string['notification_remediation_body']    = 'Based on your attempts on "{$a->scenario}", additional coaching has been scheduled for you.';
$string['notification_manager_report_subject'] = 'Weekly Team Roleplay Performance Report';
$string['noduedate']                        = 'No due date';
$string['passed']                           = 'Passed';
$string['needspractice']                    = 'Needs Practice';
