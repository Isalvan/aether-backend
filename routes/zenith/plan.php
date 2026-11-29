<?php

use Illuminate\Support\Facades\Route;
use Zenith\Planning\Http\Controllers\PlanController;
use Zenith\Planning\Http\Controllers\PlanTemplateController;

Route::get('plan', [PlanController::class, 'show']);
Route::put('plan', [PlanController::class, 'replace']);
Route::get('plan/day', [PlanController::class, 'day']);
Route::delete('plan/pending', [PlanController::class, 'discardPending']);
Route::get('plan/versions', [PlanController::class, 'versions']);
Route::post('plan/save-as-template', [PlanController::class, 'saveAsTemplate']);
Route::get('plan-templates', [PlanTemplateController::class, 'index']);
Route::post('plan-templates', [PlanTemplateController::class, 'store']);
Route::get('plan-templates/{template}', [PlanTemplateController::class, 'show']);
Route::put('plan-templates/{template}', [PlanTemplateController::class, 'replace']);
Route::delete('plan-templates/{template}', [PlanTemplateController::class, 'destroy']);
Route::post('plan-templates/{template}/apply', [PlanTemplateController::class, 'apply']);
