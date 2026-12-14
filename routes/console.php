<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('ops:retention')->dailyAt('03:10')->withoutOverlapping();
