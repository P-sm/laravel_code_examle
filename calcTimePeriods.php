/**
 * Calculation of night and day flight time,
 * total flight duty period duration,
 * and number of landings
 * for one or multiple flights without rest periods.
 */
public static function calcTimePeriods($flights): object
{
    // Get aircraft parameters
    $options = json_decode($flights[0]['aircraft_type']->option->json_value);
    
    // Use timezone of first airport as base time
    // TODO: Change to timezone where PIC stayed more than 48 hours or PIC's base time
    $arr = []; // Array for collecting all event timestamps
    
    // Handle flights that span multiple days
    $shiftStartTimeUTC = CarbonImmutable::parse($flights[0]['offblock']); // Takeoff time UTC
    $startTime = Airport::getLocalTimeStatic($shiftStartTimeUTC, $flights[0]['dep_airport']); // Convert to base timezone
    $startTime = $startTime->modify('-' . $options->Pre_flight_work . ' minutes'); // Subtract pre-flight preparation time
    
    $arr[] = [
        'name' => 'off',
        'time' => $startTime,
    ];
    
    // Landing time
    $shiftEndTimeUTC = CarbonImmutable::parse(end($flights)['onblock']);
    $endTime = Airport::getLocalTimeStatic($shiftEndTimeUTC, $flights[0]['dep_airport']);
    $endTime = $endTime->modify('+' . $options->Post_flight_work . ' minutes');
    
    $arr[] = [
        'name' => 'on',
        'time' => $endTime,
    ];
    
    // Add morning/evening markers for each day in the flight period
    $day = $startTime;
    while ($day->startOfDay() <= $endTime->startOfDay()) {
        $arr[] = [
            'name' => 'morning',
            'time' => $day->setHour(6)->setMinute(0),
        ];
        $arr[] = [
            'name' => 'evening',
            'time' => $day->setHour(22)->setMinute(0),
        ];
        $day = $day->modify('+1 day');
    }
    
    $dbg = [];
    $dbg[] = ['arr' => $arr];
    
    // Sort all timestamps in chronological order
    usort($arr, function ($a, $b) {
        return ($a['time'] < $b['time']) ? -1 : 1;
    });
    
    // Slice events to only include those between takeoff and landing
    $arrSliced = [];
    foreach ($arr as $v) {
        if ($v['name'] == 'on') {
            $arrSliced[] = $v;
            break;
        } elseif ($v['name'] == 'off' || count($arrSliced) > 0) {
            $arrSliced[] = $v;
        }
    }
    
    $dbg[] = ['arrSliced' => $arrSliced];
    
    // Initialize time counters
    $now = new \DateTimeImmutable();
    $nightInterval = $dayInterval = $now;
    
    // Calculate day and night intervals
    foreach ($arrSliced as $k => $v) {
        if ($v['name'] == 'off') {
            continue;
        }
        
        $previous = $arrSliced[$k - 1];
        
        switch ($v['name']) {
            case 'morning':
                $nightInterval = $nightInterval->add($v['time']->diff($previous['time']));
                break;
            case 'evening':
                $dayInterval = $dayInterval->add($v['time']->diff($previous['time']));
                break;
            case 'on':
                switch ($previous['name']) {
                    case 'morning':
                        $dayInterval = $dayInterval->add($v['time']->diff($previous['time']));
                        break;
                    case 'evening':
                        $nightInterval = $nightInterval->add($v['time']->diff($previous['time']));
                        break;
                    case 'off':
                        if ($v['time']->hour >= 6 && $v['time']->hour < 22) {
                            $dayInterval = $dayInterval->add($v['time']->diff($previous['time']));
                        } else {
                            $nightInterval = $nightInterval->add($v['time']->diff($previous['time']));
                        }
                        break;
                }
                break;
        }
        
        $dbg[] = [
            'd' => $dayInterval->diff($now),
            'n' => $nightInterval->diff($now),
        ];
    }
    
    // Get final intervals
    $nightInterval = $nightInterval->diff($now);
    $dayInterval = $dayInterval->diff($now);
    
    // Determine if this is a night or day flight duty period
    $interval = ((new \DateTimeImmutable())->add($dayInterval) > (new \DateTimeImmutable())->add($nightInterval))
        ? 'day'
        : 'night';
    
    // Calculate total duration and landings
    $d = new \DateTimeImmutable();
    $time = $d->diff($d->add($dayInterval)->add($nightInterval));
    $landings = count($flights);
    
    return (object)[
        'dayInterval' => $dayInterval,
        'nightInterval' => $nightInterval,
        'interval' => $interval,
        'time' => $time,
        'landings' => $landings,
        'shiftStartTimeUTC' => $shiftStartTimeUTC,
        'shiftEndTimeUTC' => $shiftEndTimeUTC,
        'text' => 'dayInterval=' . $dayInterval->format('%d days %H:%I') 
            . ' nightInterval=' . $nightInterval->format('%d days %H:%I') 
            . ' landings=' . $landings,
        'dbg' => $dbg,
    ];
}
